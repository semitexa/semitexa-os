<?php

declare(strict_types=1);

namespace Semitexa\Os\Tests\Unit\Service;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Http\Client\HttpRequest;
use Semitexa\Core\Http\Client\HttpResponse;
use Semitexa\Core\Http\Client\HttpTransportKind;
use Semitexa\Core\Http\Exception\HttpTransportException;
use Semitexa\Llm\Domain\Contract\LlmRouteOverrideInterface;
use Semitexa\Llm\Domain\Enum\LlmFailure;
use Semitexa\Llm\Domain\Model\LlmRequest;
use Semitexa\Llm\Domain\Model\LlmResponse;
use Semitexa\Os\Application\Service\ModelConnectionDesk;
use Semitexa\Os\Application\Service\ModelConnections;
use Semitexa\Os\Application\Service\ModelConnectionsView;
use Semitexa\Os\Application\Service\ModelKeys;
use Semitexa\Os\Application\Service\OsWords;
use Semitexa\Os\Domain\Enum\ModelConnectionRefusal as Refusal;
use Semitexa\Os\Domain\Exception\ModelConnectionRefusedException;
use Semitexa\Os\Domain\Model\ModelConnection;
use Semitexa\Os\Tests\Fixtures\HasModelConnections;

/** What the server's owner does with the connections to model providers, and what every caller of a model gets of it. */
final class ModelConnectionsTest extends TestCase
{
    use HasModelConnections;

    private const string KEY = 'made-up-key-of-a-test';
    private const string OTHER_KEY = 'another-made-up-key';

    protected function setUp(): void
    {
        $this->set('LLM_BACKEND', 'gemini');
        $this->set('APP_SECRET', 'made-up-secret-of-a-test-one');
        $this->set('APP_SECRET_PREVIOUS', '');
        $this->emptyDatabase();
    }

    protected function tearDown(): void
    {
        $this->restoreEnvironment();
    }

    #[Test]
    public function a_connection_is_tried_with_its_provider_and_then_serves_every_call(): void
    {
        $this->providersAgree();
        $desk = $this->worker();
        $before = $this->ask();

        [$stored, $did] = $desk->save($this->wanted(models: ['one', 'two']), self::KEY, 'account-1', new \DateTimeImmutable('2026-12-26 10:00'));

        self::assertSame('added', $did);
        self::assertSame(['GET /v1beta/models/one', 'GET /v1beta/models/two'], $this->askedOf('generativelanguage.googleapis.com'));
        self::assertSame(['account-1', '2026-12-26 10:00'], [$stored->getKeySetBy(), $stored->getKeySetAt()?->format('Y-m-d H:i')]);
        $answer = $this->ask();
        self::assertSame(['hi', 'hi'], [$before->content, $answer->content]);
        self::assertSame(['https://gemini.settings.test', self::KEY_OF_SETTINGS], $this->callOf(0));
        self::assertSame(['https://generativelanguage.googleapis.com', self::KEY], $this->callOf(1));
    }

    #[Test]
    public function a_provider_another_package_brings_is_sent_the_stored_key_and_no_other(): void
    {
        $this->providersAgree();
        $this->http = $this->http->when('POST', '#/answers$#', HttpResponse::make(200, 'hi from acme'));
        $desk = $this->worker();

        $desk->save($this->wanted(provider: 'acme', models: ['large']), self::KEY, 'account-1', new \DateTimeImmutable());

        self::assertSame(['GET /v1/models/large'], $this->askedOf('api.acme.test'));
        self::assertSame('hi from acme', $this->ask()->content);
        self::assertSame(['https://api.acme.test', self::KEY], $this->callOf(0));
    }

    /** @return iterable<string, array{HttpResponse|HttpTransportException, Refusal, string}> */
    public static function refusals(): iterable
    {
        yield 'the key' => [HttpResponse::make(401, '{}'), Refusal::KeyRefused, 'apiKey'];
        yield 'the model' => [HttpResponse::make(404, '{}'), Refusal::ModelUnknown, 'models'];
        yield 'an account without money' => [HttpResponse::make(402, '{}'), Refusal::NoCredit, ''];
        yield 'an account at its limit' => [HttpResponse::make(429, '{"error":{"status":"RESOURCE_EXHAUSTED","details":[{"violations":[{"quotaId":"GenerateRequestsPerDayPerProjectPerModel"}]}]}}'), Refusal::QuotaUsedUp, ''];
        yield 'another server than a provider' => [HttpResponse::make(200, '<html>Hello</html>'), Refusal::AnotherAnswer, ''];
        yield 'asked too often' => [HttpResponse::make(429, '{}'), Refusal::AskedTooOften, ''];
        yield 'a failure of its own' => [HttpResponse::make(503, '{}'), Refusal::ProviderFailed, ''];
        yield 'no answer' => [new HttpTransportException(HttpTransportKind::Timeout, 'GET', 'https://generativelanguage.googleapis.com/v1beta/models/one', 'timed out'), Refusal::NoAnswer, ''];
    }

    #[Test]
    #[DataProvider('refusals')]
    public function what_its_provider_does_not_take_is_not_stored(HttpResponse|HttpTransportException $answer, Refusal $refusal, string $field): void
    {
        $desk = $this->worker();
        $this->http->queue($answer);

        $said = $this->refused(fn () => $desk->save($this->wanted(), self::KEY, '', new \DateTimeImmutable()));

        self::assertSame([$refusal, $field, ['model' => 'one']], [$said->refusal, $said->refusal->field(), $said->params]);
        self::assertSame([], $this->rows());
        $this->providersAgree();
        $this->ask();
        self::assertSame(['https://gemini.settings.test', self::KEY_OF_SETTINGS], $this->callOf(0));
    }

    #[Test]
    public function a_new_key_that_is_refused_leaves_the_old_one_at_work(): void
    {
        $desk = $this->worker();
        $this->http->queue(HttpResponse::make(200, '{"name":"models/one"}'), HttpResponse::make(401, '{}'));
        [$stored] = $desk->save($this->wanted(), self::KEY, 'account-1', new \DateTimeImmutable());
        $row = $this->rows();

        $said = $this->refused(fn () => $desk->save($this->wanted($stored), self::OTHER_KEY, 'account-2', new \DateTimeImmutable()));

        self::assertSame(Refusal::KeyRefused, $said->refusal);
        self::assertSame($row, $this->rows());
        $this->providersAgree();
        $this->ask();
        self::assertSame(['https://generativelanguage.googleapis.com', self::KEY], $this->callOf(0));

        [$changed, $did] = $desk->save($this->wanted($stored), self::OTHER_KEY, 'account-2', new \DateTimeImmutable());
        $this->ask();
        self::assertSame(['key_changed', 'account-2'], [$did, $changed->getKeySetBy()]);
        self::assertSame(['https://generativelanguage.googleapis.com', self::OTHER_KEY], $this->callOf(1));
    }

    #[Test]
    public function other_models_are_asked_about_with_the_stored_key(): void
    {
        $desk = $this->worker();
        $this->http->queue(HttpResponse::make(200, '{"name":"models/one"}'), HttpResponse::make(200, '{"name":"models/one"}'), HttpResponse::make(404, '{}'));
        [$stored] = $desk->save($this->wanted(), self::KEY, 'account-1', new \DateTimeImmutable());
        $row = $this->rows();

        $said = $this->refused(fn () => $desk->save($this->wanted($stored, models: ['one', 'two']), '', '', new \DateTimeImmutable()));

        self::assertSame([Refusal::ModelUnknown, ['model' => 'two'], $row], [$said->refusal, $said->params, $this->rows()]);
        self::assertSame(array_fill(0, 3, self::KEY), array_map(static fn (HttpRequest $request): ?string => $request->header('x-goog-api-key'), $this->http->recorded()));
    }

    #[Test]
    public function the_key_lies_nowhere_in_the_open(): void
    {
        $this->providersAgree();
        $desk = $this->worker();
        [$stored] = $desk->save($this->wanted(), self::KEY, '', new \DateTimeImmutable());
        $trace = ini_set('zend.exception_ignore_args', '0');
        $length = ini_set('zend.exception_string_param_max_len', '100');
        try {
            $said = $this->refused(fn () => $desk->save($this->wanted(address: 'http://203.0.113.7'), self::KEY, '', new \DateTimeImmutable()));
        } finally {
            ini_set('zend.exception_ignore_args', (string) $trace);
            ini_set('zend.exception_string_param_max_len', (string) $length);
        }

        self::assertSame(Refusal::KeyOverHttp, $said->refusal);
        self::assertStringContainsString('ModelConnectionDesk->save(', (string) $said);
        self::assertStringContainsString('SensitiveParameterValue', (string) $said);
        $sealed = $this->rows()[0]['sealed_key'];
        self::assertIsString($sealed);
        self::assertStringStartsWith('se1.', $sealed);
        $this->http->reset(); // it holds what was sent, the key with it
        foreach ([(string) $said, json_encode($this->rows(), JSON_THROW_ON_ERROR), print_r($stored, true), print_r($this->source->connections(), true), print_r($this->models->provider(), true)] as $i => $text) {
            self::assertSame(0, substr_count($text, self::KEY), 'place ' . $i);
        }
    }

    #[Test]
    public function after_a_rotation_of_the_app_secret_the_keys_open_and_are_sealed_anew(): void
    {
        $this->providersAgree();
        [$stored] = $this->worker()->save($this->wanted(), self::KEY, '', new \DateTimeImmutable());
        $before = $this->rows()[0];

        $this->set('APP_SECRET', 'made-up-secret-of-a-test-two');
        $this->set('APP_SECRET_PREVIOUS', 'made-up-secret-of-a-test-one');
        $desk = $this->worker();
        $this->ask();
        self::assertSame(self::KEY, $this->callOf(0)[1]);
        $after = $this->rows()[0];
        self::assertNotSame([$before['sealed_key'], $before['sealed_with']], [$after['sealed_key'], $after['sealed_with']]);
        self::assertSame(ModelKeys::mark(), $after['sealed_with']);

        // The former secret is not needed any more, and whoever had the window open can still save.
        $this->set('APP_SECRET_PREVIOUS', '');
        $this->worker();
        $this->ask();
        self::assertSame(self::KEY, $this->callOf(1)[1]);
        [, $did] = $desk->save($this->wanted($stored, name: 'Renamed'), '', '', new \DateTimeImmutable());
        self::assertSame('changed', $did);
    }

    /** What was read before a key was sealed anew has the former seal: written back, it would need the former secret again. */
    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function a_change_after_a_rotation_keeps_the_new_seal(bool $isChosen): void
    {
        $this->providersAgree();
        [$stored] = $this->worker()->save($this->wanted(), self::KEY, '', new \DateTimeImmutable());
        $this->set('APP_SECRET', 'made-up-secret-of-a-test-two');
        $this->set('APP_SECRET_PREVIOUS', 'made-up-secret-of-a-test-one');
        $desk = $this->worker();

        $isChosen ? self::choose($desk, $stored) : $desk->save($this->wanted($stored, name: 'Renamed'), '', '', new \DateTimeImmutable());

        self::assertSame(ModelKeys::mark(), $this->rows()[0]['sealed_with']);
        $this->set('APP_SECRET_PREVIOUS', '');
        $this->worker();
        $this->ask();
        self::assertSame(['https://generativelanguage.googleapis.com', self::KEY], $this->callOf(0));
    }

    #[Test]
    public function a_key_that_does_not_open_is_said_and_no_other_key_is_used(): void
    {
        $this->providersAgree();
        [$stored] = $this->worker()->save($this->wanted(), self::KEY, '', new \DateTimeImmutable());
        $this->set('APP_SECRET', 'made-up-secret-of-a-test-two');
        $desk = $this->worker();

        $answer = $this->ask();

        self::assertSame([false, LlmFailure::Unconfigured, []], [$answer->success, $answer->failure, $this->askedOf('gemini.settings.test')]);
        self::assertSame(Refusal::KeyDoesNotOpen, $this->refused(fn () => $desk->check($stored->getId()))->refusal);
        [, $did] = $desk->save($this->wanted($stored), self::OTHER_KEY, '', new \DateTimeImmutable());
        self::assertSame(['key_changed', 'hi'], [$did, $this->ask()->content]);
    }

    /** A chat asks for the key some twenty times a turn. */
    #[Test]
    public function a_key_that_does_not_open_is_written_down_once_a_minute_and_without_the_key(): void
    {
        $this->providersAgree();
        $this->worker()->save($this->wanted(), self::KEY, '', new \DateTimeImmutable());
        $sealed = $this->rows()[0]['sealed_key'];
        $this->set('APP_SECRET', 'made-up-secret-of-a-test-two');
        $this->worker();

        $written = $this->written(function (): void {
            $this->source->connections();
            $this->source->connections();
            $said = new \ReflectionProperty($this->source, 'saidAt');
            /** @var array<string, int> $at */
            $at = $said->getValue($this->source);
            $said->setValue($this->source, array_map(static fn (int $at): int => $at - 60, $at));
            $this->source->connections();
        });

        self::assertSame(2, substr_count($written, 'does not open: APP_SECRET is another one'), $written);
        self::assertSame([0, 0], [substr_count($written, self::KEY), substr_count($written, (string) $sealed)]);
    }

    #[Test]
    public function a_key_that_could_not_be_sealed_anew_is_used_all_the_same(): void
    {
        $this->providersAgree();
        $this->worker()->save($this->wanted(), self::KEY, '', new \DateTimeImmutable());
        $this->set('APP_SECRET', 'made-up-secret-of-a-test-two');
        $this->set('APP_SECRET_PREVIOUS', 'made-up-secret-of-a-test-one');
        $this->worker();
        $this->stored->serving('default');
        $this->orm->getAdapter()->execute('DROP TABLE os_model_connection');

        $written = $this->written(function (): void {
            self::assertSame(self::KEY, $this->source->connections()[0]->key());
        });

        self::assertSame(1, substr_count($written, 'could not be sealed anew'), $written);
    }

    #[Test]
    public function what_one_worker_stores_the_others_use_two_seconds_later(): void
    {
        $this->providersAgree();
        $first = $this->worker();
        [$stored] = $first->save($this->wanted(), self::KEY, '', new \DateTimeImmutable());
        $this->worker();
        $this->ask();
        self::assertSame(self::KEY, $this->callOf(0)[1]);

        $first->save($this->wanted($stored), self::OTHER_KEY, '', new \DateTimeImmutable());
        $read = new \ReflectionProperty(ModelConnections::class, 'read');
        /** @var array<string, array{list<ModelConnection>, float}> $kept */
        $kept = $read->getValue($this->stored);
        self::assertSame(['default'], array_keys($kept));
        $read->setValue($this->stored, ['default' => [$kept['default'][0], $kept['default'][1] - 2.0]]);
        $this->ask();
        self::assertSame(self::OTHER_KEY, $this->callOf(1)[1]);
    }

    #[Test]
    public function a_site_with_a_connection_of_its_own_is_served_by_it_alone(): void
    {
        $this->providersAgree();
        $this->worker()->save($this->wanted(), self::KEY, '', new \DateTimeImmutable());
        $own = new ModelConnection('01a2b000-0000-7000-8000-000000000001', 'site-a', 'Its own', 'anthropic', '', ['claude'], chosenAt: 1);
        $this->stored->add($own->sealed((new ModelKeys())->seal(self::OTHER_KEY, $own), ModelKeys::mark()));

        $owners = [];
        foreach (['site-a', 'site-b', 'default'] as $site) {
            $this->worker($site);
            $owners[$site] = array_map(static fn ($connection): array => [$connection->name, $connection->owner], $this->source->connections());
        }

        self::assertSame(['site-a' => [['Its own', 'site-a']], 'site-b' => [['Main', null]], 'default' => [['Main', null]]], $owners);
        // Nor does the owner's window show it, or reach it by its id.
        $desk = $this->worker();
        self::assertSame(['Main'], self::names($desk));
        self::assertSame(Refusal::Gone, $this->refused(fn () => $desk->remove($own->getId(), 0))->refusal);
    }

    #[Test]
    #[TestWith(['gemini', 'https://proxy.example.com/v1beta'])]
    #[TestWith(['anthropic', ''])]
    public function the_stored_key_goes_to_no_other_address_or_provider(string $provider, string $address): void
    {
        $this->providersAgree();
        $desk = $this->worker();
        [$stored] = $desk->save($this->wanted(), self::KEY, '', new \DateTimeImmutable());
        $row = $this->rows();
        $this->http->reset();

        $said = $this->refused(fn () => $desk->save($this->wanted($stored, provider: $provider, address: $address), '', '', new \DateTimeImmutable()));

        self::assertSame([Refusal::KeyOfAnotherAddress, [], $row], [$said->refusal, $this->http->recorded(), $this->rows()]);
    }

    /** A sealed key opens in its own row alone: for its provider at its address, for the site it was given to. */
    #[Test]
    #[TestWith(["address = 'https://elsewhere.example.com'"])]
    #[TestWith(["provider = 'anthropic'"])]
    #[TestWith(["tenant_id = 'default'"])]
    #[TestWith(["id = '01a2b000-0000-7000-8000-000000000001'"])]
    public function a_row_changed_by_hand_in_the_database_gets_no_key(string $change): void
    {
        $this->providersAgree();
        $this->worker()->save($this->wanted(), self::KEY, '', new \DateTimeImmutable());
        $this->http->reset();
        $this->orm->getAdapter()->execute('UPDATE os_model_connection SET ' . $change);
        $this->worker();

        $answer = $this->ask();

        self::assertSame([LlmFailure::Unconfigured, []], [$answer->failure, $this->http->recorded()]);
    }

    /** As one kept from a time of other rules may be. */
    #[Test]
    public function a_key_stored_for_an_address_it_may_not_go_to_stays_here(): void
    {
        $this->providersAgree();
        $this->worker();
        $open = new ModelConnection('01a2b000-0000-7000-8000-000000000001', ModelConnections::PLATFORM, 'Open', 'gemini', 'http://203.0.113.7', ['one']);
        $this->stored->add($open->sealed((new ModelKeys())->seal(self::KEY, $open), ModelKeys::mark()));

        $answer = $this->ask();

        self::assertSame([LlmFailure::Unconfigured, []], [$answer->failure, $this->http->recorded()]);
    }

    #[Test]
    public function a_key_changed_while_the_old_one_was_sealed_anew_stays(): void
    {
        $this->providersAgree();
        $desk = $this->worker();
        [$stored] = $desk->save($this->wanted(), self::KEY, '', new \DateTimeImmutable());
        $desk->save($this->wanted($stored), self::OTHER_KEY, '', new \DateTimeImmutable());
        $row = $this->rows();

        $this->stored->sealAnew($stored, (new ModelKeys())->seal(self::KEY, $stored), ModelKeys::mark());

        self::assertSame($row, $this->rows());
    }

    #[Test]
    public function another_name_alone_is_nothing_to_ask_the_provider_about(): void
    {
        $this->providersAgree();
        $desk = $this->worker();
        [$stored] = $desk->save($this->wanted(), self::KEY, 'account-1', new \DateTimeImmutable('2026-12-26 10:00'));
        $this->http->reset();
        $row = $this->rows()[0];

        // Its provider's own address is no other address, also when it is written out.
        [$renamed, $did] = $desk->save($this->wanted($stored, name: 'Renamed', address: 'https://generativelanguage.googleapis.com/v1beta/'), '', 'account-2', new \DateTimeImmutable('+1 hour'));

        self::assertSame(['changed', 'Renamed', []], [$did, $renamed->getName(), $this->http->recorded()]);
        self::assertSame(['name' => 'Renamed', 'revision' => 1] + $row, array_replace(['name' => '', 'revision' => 0], $this->rows()[0]));
        self::assertSame(['account-1', '2026-12-26 10:00'], [$renamed->getKeySetBy(), $renamed->getKeySetAt()?->format('Y-m-d H:i')]);
        // To whoever remembers it by its mark (one set aside, an answer about its health) it is another one from now on.
        self::assertCount(2, array_unique([$this->source->opened($stored, null)->mark(), $this->source->connections()[0]->mark()]));
        $this->providersAgree();
        $this->ask();
        self::assertSame(['https://generativelanguage.googleapis.com', self::KEY], $this->callOf(0));
    }

    #[Test]
    public function a_task_is_served_by_the_model_chosen_for_it_and_the_rest_by_the_main_one(): void
    {
        $this->providersAgree();
        $desk = $this->worker();

        [$stored] = $desk->save($this->wanted(models: ['one', 'two']), self::KEY, '', new \DateTimeImmutable(), ['chat' => 'two', 'seo' => '']);

        self::assertSame([['chat' => 'two'], '{"chat":"two"}'], [$stored->getRoutes(), $this->rows()[0]['routes']]);
        self::assertSame(['two', 'one', 'one'], $this->asked());
        $this->worker();
        self::assertSame(['two', 'one', 'one'], $this->asked(), 'and so in every worker');

        self::choose($desk, $stored);
        $this->set('APP_SECRET', 'made-up-secret-of-a-test-two');
        $this->set('APP_SECRET_PREVIOUS', 'made-up-secret-of-a-test-one');
        $this->worker();
        $this->ask();
        $desk = $this->worker();
        self::assertSame([['chat' => 'two'], ['two', 'one', 'one']], [$desk->all()[0]->getRoutes(), $this->asked()], 'once it was chosen, and its key sealed anew');

        $desk->save($this->wanted($desk->all()[0]), '', '', new \DateTimeImmutable(), ['chat' => '', 'seo' => 'one']);
        self::assertSame(['{"seo":"one"}', ['one', 'one', 'one']], [$this->rows()[0]['routes'], $this->asked()]);
        $desk->save($this->wanted($desk->all()[0]), '', '', new \DateTimeImmutable(), ['chat' => '', 'seo' => '']);
        self::assertNull($this->rows()[0]['routes']);
    }

    #[Test]
    public function a_task_is_given_no_model_the_connection_does_not_have(): void
    {
        $this->providersAgree();
        $desk = $this->worker();
        $long = str_repeat('long', 20);

        $said = [
            $this->refused(fn () => $desk->save($this->wanted(models: ['one', 'two']), self::KEY, '', new \DateTimeImmutable(), ['chat' => 'two', 'seo' => 'three'])),
            $this->refused(fn () => $desk->save($this->wanted(), self::KEY, '', new \DateTimeImmutable(), ['chat' => $long])),
        ];

        self::assertSame([[Refusal::NotOneOfTheModels, 'routes', ['model' => 'three']], [Refusal::NotOneOfTheModels, 'routes', ['model' => str_repeat('long', 10)]]], array_map(
            static fn (ModelConnectionRefusedException $e): array => [$e->refusal, $e->refusal->field(), $e->params],
            $said,
        ));
        self::assertSame([[], []], [$this->rows(), $this->http->recorded()], 'and nobody was asked about it');
    }

    /**
     * An application's own rule goes before what is chosen here, and the window showed the choice as what serves the
     * task (review, os#102). It is told by the same reading the resolver has: names it does not know count for nothing.
     *
     * @param list<string>|null $members
     */
    #[Test]
    #[TestWith([['nobody', ' Anthropic : claude-opus-5-5 '], true, 'anthropic'])]
    #[TestWith([['nobody:x', ''], false, 'gemini'])]
    #[TestWith([[], false, 'gemini'])]
    #[TestWith([null, false, 'gemini'])]
    public function a_task_whose_model_the_project_names_is_told_apart(?array $members, bool $decided, string $serves): void
    {
        $rule = new class ($members) implements LlmRouteOverrideInterface {
            /** @param list<string>|null $members */
            public function __construct(private ?array $members) {}

            public function members(string $route): ?array
            {
                return match ($route) {
                    'chat' => $this->members,
                    'seo' => throw new \RuntimeException('no answer'),
                    default => null,
                };
            }
        };
        $this->set('LLM_ROUTE_CHAT', '');
        $this->set('LLM_ROUTE_SEO', '');
        $this->worker();
        new \ReflectionProperty($this->models, 'routeOverride')->setValue($this->models, $rule);
        $kinds = new \ReflectionProperty($this->models, 'providers')->getValue($this->models);
        $view = $this->createWithDependencies(ModelConnectionsView::class, ['routes' => $this->routes(), 'kinds' => $kinds, 'routeOverride' => $rule]);

        self::assertSame(['seo' => false, 'chat' => $decided], array_column($view->tasks(new OsWords('en')), 'decided', 'route'));
        self::assertSame($serves, $this->models->route('chat')->name());
    }

    /** Neither does a page that was opened before there were tasks, nor a worker that cannot look for them. */
    #[Test]
    public function what_is_not_said_of_the_tasks_changes_nothing_but_a_model_that_is_gone(): void
    {
        $this->providersAgree();
        $desk = $this->worker();
        $desk->save($this->wanted(models: ['one', 'two', 'three']), self::KEY, '', new \DateTimeImmutable(), ['chat' => 'two', 'seo' => 'three']);
        $this->http->reset();

        [$renamed] = $desk->save($this->wanted($desk->all()[0], name: 'Renamed'), '', '', new \DateTimeImmutable());
        [$other] = $desk->save($this->wanted($desk->all()[0]), '', '', new \DateTimeImmutable(), ['chat' => 'one']);
        self::assertEquals([['chat' => 'two', 'seo' => 'three'], ['chat' => 'one', 'seo' => 'three']], [$renamed->getRoutes(), $other->getRoutes()]);

        // A worker that is about to end may not know who asks for what any more.
        $this->tasks = [];
        [$unsure] = $this->worker()->save($this->wanted($desk->all()[0]), '', '', new \DateTimeImmutable(), ['chat' => 'two', 'seo' => '']);
        self::assertEquals([['chat' => 'one', 'seo' => 'three'], []], [$unsure->getRoutes(), $this->http->recorded()]);

        $this->providersAgree();
        [$fewer] = $desk->save($this->wanted($desk->all()[0], models: ['one', 'two']), '', '', new \DateTimeImmutable());
        self::assertSame(['chat' => 'one'], $fewer->getRoutes());
    }

    #[Test]
    public function another_model_for_a_task_alone_is_nothing_to_ask_the_provider_about(): void
    {
        $this->providersAgree();
        $desk = $this->worker();
        $desk->save($this->wanted(models: ['one', 'two']), self::KEY, '', new \DateTimeImmutable());
        $this->http->reset();

        [$changed, $did] = $desk->save($this->wanted($desk->all()[0]), '', '', new \DateTimeImmutable(), ['chat' => 'two']);

        self::assertSame(['changed', ['chat' => 'two'], []], [$did, $changed->getRoutes(), $this->http->recorded()]);
    }

    #[Test]
    public function of_a_task_that_nobody_asks_for_any_more_nothing_is_kept(): void
    {
        $this->providersAgree();
        $desk = $this->worker();
        [$stored] = $desk->save($this->wanted(models: ['one', 'two']), self::KEY, '', new \DateTimeImmutable(), ['chat' => 'two', 'gone' => 'two', 'gone-too' => 'three']);

        self::assertSame(['chat' => 'two'], $stored->getRoutes());
    }

    /** @param array<string, string> $read */
    #[Test]
    #[TestWith(['not json', []])]
    #[TestWith(['["two"]', []])]
    #[TestWith(['{"chat":{"model":"two"}}', []])]
    #[TestWith(['{"chat":"three"}', ['chat' => 'three']])]
    public function a_row_that_says_nothing_usable_of_the_tasks_gives_them_the_main_model(string $routes, array $read): void
    {
        $this->providersAgree();
        $this->worker()->save($this->wanted(models: ['one', 'two']), self::KEY, '', new \DateTimeImmutable());
        $this->orm->getAdapter()->execute('UPDATE os_model_connection SET routes = :routes', ['routes' => $routes]);

        self::assertSame([$read, ['one', 'one', 'one']], [$this->worker()->all()[0]->getRoutes(), $this->asked()]);
    }

    #[Test]
    public function the_first_is_in_use_and_another_once_it_is_chosen(): void
    {
        $this->providersAgree();
        $desk = $this->worker();
        [$first] = $desk->save($this->wanted(name: 'First'), self::KEY, '', new \DateTimeImmutable());
        usleep(1100); // ids of one millisecond are in no order
        [$second] = $desk->save($this->wanted(name: 'Second', provider: 'anthropic', models: ['claude']), self::OTHER_KEY, '', new \DateTimeImmutable());
        self::assertSame(['First', 'Second'], self::names($desk));

        $this->http->reset();
        $this->http->queue(HttpResponse::make(401, '{}'));
        self::assertSame(Refusal::KeyRefused, $this->refused(static fn () => self::choose($desk, $second))->refusal);
        self::assertSame(['First', 'Second'], self::names($desk));

        $this->providersAgree();
        self::choose($desk, $second);
        self::assertSame(['Second', 'First'], self::names($desk));
        $this->ask();
        self::assertSame(['https://api.anthropic.com', self::OTHER_KEY], $this->callOf(0));

        // It stays in use under another name and with another key.
        [$second] = $desk->save($this->wanted($desk->all()[0], name: 'Best'), self::KEY, '', new \DateTimeImmutable());
        [$second] = $desk->save($this->wanted($desk->all()[0], name: 'Best of all'), '', '', new \DateTimeImmutable());
        self::assertSame(['Best of all', 'First'], self::names($desk));

        // The last choice counts, also when the clock was ahead at the one before.
        $this->orm->getAdapter()->execute("UPDATE os_model_connection SET chosen_at = 4102444800000000 WHERE name = 'Best of all'");
        self::choose($desk, $first);
        self::assertSame(['First', 'Best of all'], self::names($desk));
        self::choose($desk, $second);
        self::assertSame(['Best of all', 'First'], self::names($desk));

        self::assertSame('anthropic', $this->models->provider()->name());
        $desk->remove($second->getId(), $desk->all()[0]->getRevision());
        self::assertSame([$first->getId()], array_map(static fn (ModelConnection $one): string => $one->getId(), $desk->all()));
        self::assertSame('gemini', $this->models->provider()->name());
    }

    #[Test]
    public function nothing_is_saved_over_a_change_its_author_has_not_seen(): void
    {
        $this->providersAgree();
        $desk = $this->worker();
        [$stored] = $desk->save($this->wanted(), self::KEY, '', new \DateTimeImmutable());
        $desk->save($this->wanted($stored, name: 'Renamed'), '', '', new \DateTimeImmutable());

        self::assertSame(Refusal::ChangedMeanwhile, $this->refused(fn () => $desk->save($this->wanted($stored, name: 'Mine'), '', '', new \DateTimeImmutable()))->refusal);
        self::assertSame(Refusal::ChangedMeanwhile, $this->refused(fn () => $desk->remove($stored->getId(), $stored->getRevision()))->refusal);
        self::assertSame(Refusal::ChangedMeanwhile, $this->refused(fn () => $desk->choose($stored->getId(), $stored->getRevision()))->refusal);
        self::assertSame(['Renamed'], self::names($desk));

        $desk->remove($stored->getId(), $desk->all()[0]->getRevision());
        self::assertSame([Refusal::Gone, Refusal::Gone], [
            $this->refused(fn () => $desk->check($stored->getId()))->refusal,
            $this->refused(fn () => $desk->save($this->wanted($stored), self::KEY, '', new \DateTimeImmutable()))->refusal,
        ]);
        self::assertSame([], $this->rows());
    }

    #[Test]
    public function a_provider_without_a_key_needs_an_address_of_the_owners(): void
    {
        $this->providersAgree();
        $desk = $this->worker();
        $ollama = fn (string $address): ModelConnection => $this->wanted(provider: 'remote_ollama', address: $address, models: ['gemma4:e2b']);

        self::assertSame(Refusal::NoAddress, $this->refused(fn () => $desk->save($ollama(''), '', '', new \DateTimeImmutable()))->refusal);
        self::assertSame(Refusal::NotAnAddress, $this->refused(fn () => $desk->save($ollama('file:///etc/passwd'), '', '', new \DateTimeImmutable()))->refusal);
        [$stored] = $desk->save($ollama('http://203.0.113.7:11434/'), 'typed all the same', '', new \DateTimeImmutable());

        self::assertSame(['http://203.0.113.7:11434', '', null], [$stored->getAddress(), $stored->getSealedKey(), $stored->getKeySetAt()]);
        self::assertSame(['GET /api/tags'], $this->askedOf('203.0.113.7'));

        // Nor does one that is changed to it keep the key it had.
        [$keyed] = $desk->save($this->wanted(name: 'Keyed'), self::KEY, 'account-1', new \DateTimeImmutable());
        [$changed, $did] = $desk->save(new ModelConnection($keyed->getId(), ModelConnections::PLATFORM, 'Keyed', 'remote_ollama', 'http://203.0.113.7:11434', ['gemma4:e2b']), '', 'account-1', new \DateTimeImmutable());
        self::assertSame(['changed', '', '', null, ''], [$did, $changed->getSealedKey(), $changed->getSealedWith(), $changed->getKeySetAt(), $changed->getKeySetBy()]);
    }

    /** @return iterable<string, array{string, string}> */
    public static function keysThatMayBeLeftOut(): iterable
    {
        yield 'a server of one\'s own, without a key' => ['', 'http://203.0.113.7:8000'];
        yield 'a service that asks for one' => [self::KEY, 'https://ai.example.com'];
    }

    #[Test]
    #[DataProvider('keysThatMayBeLeftOut')]
    public function a_service_that_may_do_without_a_key_is_connected_either_way(#[\SensitiveParameter] string $key, string $host): void
    {
        $this->providersAgree();
        $desk = $this->worker();

        [$stored, $did] = $desk->save($this->compatible($host . '/v1'), $key, 'account-1', new \DateTimeImmutable('2026-12-26 10:00'));

        self::assertSame(['added', $key !== '', $key === '' ? '' : 'account-1'], [$did, $stored->hasKey(), $stored->getKeySetBy()]);
        self::assertSame('hi', $this->ask()->content);
        self::assertSame($desk->check($stored->getId())->getId(), $stored->getId());
        // Tried, asked and checked with that key or with none, and never with the one of the settings.
        self::assertSame([[$host, $key], [$host, $key], [$host, $key]], [$this->callOf(0), $this->callOf(1), $this->callOf(2)]);
    }

    #[Test]
    public function a_key_that_may_be_left_out_stays_with_its_address(): void
    {
        $this->providersAgree();
        $desk = $this->worker();
        $desk->save($this->compatible('https://ai.example.com/v1'), self::KEY, 'account-1', new \DateTimeImmutable());

        [$changed, $did] = $desk->save($this->wanted($desk->all()[0], models: ['two']), '', 'account-2', new \DateTimeImmutable());
        self::assertSame(['changed', true, 'account-1', ['https://ai.example.com', self::KEY]], [$did, $changed->hasKey(), $changed->getKeySetBy(), $this->callOf(1)]);

        // Another address is another service: it is asked without the key, and does without one from then on.
        [$moved, $did] = $desk->save($this->wanted($desk->all()[0], address: 'https://other.example.com/v1'), '', 'account-2', new \DateTimeImmutable());
        self::assertSame(['changed', false, null, ''], [$did, $moved->hasKey(), $moved->getKeySetAt(), $moved->getKeySetBy()]);
        self::assertSame(['https://other.example.com', ''], $this->callOf(2));

        [$keyed, $did] = $desk->save($this->wanted($desk->all()[0]), self::OTHER_KEY, 'account-2', new \DateTimeImmutable());
        self::assertSame(['key_changed', true, 'account-2', ['https://other.example.com', self::OTHER_KEY]], [$did, $keyed->hasKey(), $keyed->getKeySetBy(), $this->callOf(3)]);
    }

    #[Test]
    public function a_key_that_may_be_left_out_goes_outside_over_https_alone(): void
    {
        $this->providersAgree();
        $desk = $this->worker();
        self::assertSame(Refusal::KeyOverHttp, $this->refused(fn () => $desk->save($this->compatible('http://203.0.113.7:8000/v1'), self::KEY, '', new \DateTimeImmutable()))->refusal);
        self::assertSame([], $this->http->recorded());
        [$open] = $desk->save($this->compatible('http://203.0.113.7:8000/v1'), '', '', new \DateTimeImmutable());
        $this->http->reset();

        self::assertSame(Refusal::KeyOverHttp, $this->refused(fn () => $desk->save($this->wanted($open), self::KEY, '', new \DateTimeImmutable()))->refusal);
        // Nor is one from a time of other rules left out in silence.
        $this->orm->getAdapter()->execute("UPDATE os_model_connection SET sealed_key = 'sealed then'");
        self::assertSame(Refusal::KeyOverHttp, $this->refused(fn () => $desk->save($this->wanted($open, models: ['two']), '', '', new \DateTimeImmutable()))->refusal);
        self::assertSame([], $this->http->recorded());
    }

    /** The form shows a field for the key of the first alone: of the other it has to be said where it is asked for. */
    #[Test]
    #[TestWith(['openai_compatible', '', 401, Refusal::NoKey, 'apiKey'])]
    #[TestWith(['openai_compatible', '', 404, Refusal::ModelUnknown, 'models'])]
    #[TestWith(['openai_compatible', self::KEY, 401, Refusal::KeyRefused, 'apiKey'])]
    #[TestWith(['remote_ollama', '', 401, Refusal::AsksForAKey, 'address'])]
    public function who_asks_for_a_key_that_is_not_there_is_named(string $provider, #[\SensitiveParameter] string $key, int $status, Refusal $refusal, string $field): void
    {
        $desk = $this->worker();
        $this->http->queue(HttpResponse::make($status, '{}'));

        $said = $this->refused(fn () => $desk->save($this->wanted(provider: $provider, address: 'https://ai.example.com/v1'), $key, '', new \DateTimeImmutable()))->refusal;

        self::assertSame([$refusal, $field, []], [$said, $said->field(), $this->rows()]);
    }

    /** As one of a kind that needed none when it was stored. */
    #[Test]
    public function a_connection_whose_kind_needs_a_key_by_now_is_asked_for_one(): void
    {
        $desk = $this->worker();
        $this->stored->add(new ModelConnection('01a2b000-0000-7000-8000-000000000001', ModelConnections::PLATFORM, 'Bare', 'gemini', '', ['one']));

        self::assertSame([Refusal::NoKey, []], [$this->refused(fn () => $desk->check('01a2b000-0000-7000-8000-000000000001'))->refusal, $this->http->recorded()]);
    }

    /** Asked without it, a service that needs none would seem to work, and the owner would not learn of it: in the window and in the chat. */
    #[Test]
    public function a_key_that_may_be_left_out_and_does_not_open_is_said(): void
    {
        $this->providersAgree();
        [$stored] = $this->worker()->save($this->compatible('https://ai.example.com/v1'), self::KEY, '', new \DateTimeImmutable());
        $this->http->reset();
        $this->set('APP_SECRET', str_repeat('n', 32));
        $desk = $this->worker();
        $answer = $this->ask();

        self::assertSame([false, 'The connection "Main" has a key that cannot be used.', LlmFailure::Unconfigured], [$answer->success, $answer->error, $answer->failure]);
        self::assertSame(
            [Refusal::KeyDoesNotOpen, Refusal::KeyDoesNotOpen],
            [$this->refused(fn () => $desk->check($stored->getId()))->refusal, $this->refused(fn () => $desk->save($this->wanted($stored, models: ['two']), '', '', new \DateTimeImmutable()))->refusal],
        );
        self::assertSame([], $this->http->recorded());
    }

    #[Test]
    public function before_the_table_is_there_the_settings_serve_and_a_table_that_cannot_be_read_stops_the_call(): void
    {
        $this->providersAgree();
        $this->orm->getAdapter()->execute('DROP TABLE os_model_connection');
        self::assertSame([], $this->worker()->all());
        self::assertSame(['hi', self::KEY_OF_SETTINGS], [$this->ask()->content, $this->callOf(0)[1]]);

        $this->orm->getAdapter()->execute('CREATE TABLE os_model_connection (id TEXT)');
        $this->worker();
        $answer = $this->ask();
        self::assertSame([false, LlmFailure::Unconfigured], [$answer->success, $answer->failure]);
        self::assertCount(1, $this->askedOf('gemini.settings.test'));
    }

    /** As when a database from before this table is put in the place of the one a worker has read. */
    #[Test]
    public function a_table_that_is_gone_does_not_hold_none(): void
    {
        $this->providersAgree();
        $this->worker()->save($this->wanted(), self::KEY, '', new \DateTimeImmutable());
        self::assertSame('hi', $this->ask()->content);
        $this->orm->getAdapter()->execute('DROP TABLE os_model_connection');
        (new \ReflectionProperty(ModelConnections::class, 'read'))->setValue($this->stored, []); // two seconds later

        $answer = $this->ask();

        self::assertSame([false, LlmFailure::Unconfigured, []], [$answer->success, $answer->failure, $this->askedOf('gemini.settings.test')]);
    }

    /** @param non-empty-list<string>|null $models */
    private function wanted(?ModelConnection $over = null, ?string $name = null, ?string $provider = null, ?string $address = null, ?array $models = null): ModelConnection
    {
        return new ModelConnection(
            id: $over?->getId() ?? '',
            site: ModelConnections::PLATFORM,
            name: $name ?? $over?->getName() ?? 'Main',
            provider: $provider ?? $over?->getProvider() ?? 'gemini',
            address: $address ?? $over?->getAddress() ?? '',
            models: $models ?? $over?->getModels() ?? ['one'],
            revision: $over?->getRevision() ?? 0,
        );
    }

    private function compatible(string $address): ModelConnection
    {
        return $this->wanted(provider: 'openai_compatible', address: $address);
    }

    private function refused(\Closure $do): ModelConnectionRefusedException
    {
        try {
            $do();
        } catch (ModelConnectionRefusedException $e) {
            return $e;
        }
        self::fail('It was not refused.');
    }

    /** @return list<string> the one in use first */
    private static function names(ModelConnectionDesk $desk): array
    {
        return array_map(static fn (ModelConnection $connection): string => $connection->getName(), $desk->all());
    }

    /** Puts $connection to use as somebody does who sees it as it is now. */
    private static function choose(ModelConnectionDesk $desk, ModelConnection $connection): void
    {
        $revisions = array_column(array_map(static fn (ModelConnection $one): array => [$one->getId(), $one->getRevision()], $desk->all()), 1, 0);
        $desk->choose($connection->getId(), $revisions[$connection->getId()]);
    }

    /** A call as the assistant makes it. */
    private function ask(): LlmResponse
    {
        return $this->models->provider()->complete(new LlmRequest('system', 'hello'));
    }

    /** @return list<string> the models of the chat, of the texts for search engines and of whoever names no task */
    private function asked(): array
    {
        return [$this->models->route('chat')->model(), $this->models->route('seo')->model(), $this->models->provider()->model()];
    }

    /** @return array{string, string} where the $n-th request for an answer went, up to the path, and its key */
    private function callOf(int $n): array
    {
        $calls = array_values(array_filter($this->http->recorded(), static fn (HttpRequest $request): bool => $request->method === 'POST'));
        self::assertArrayHasKey($n, $calls);

        return [(string) preg_replace('#(?<=[^/])/(?!/).*#', '', $calls[$n]->url), (string) ($calls[$n]->header('x-goog-api-key') ?? $calls[$n]->header('x-api-key') ?? preg_replace('/^Bearer /', '', (string) $calls[$n]->header('Authorization')))];
    }

    /** @return list<string> the requests to $host */
    private function askedOf(string $host): array
    {
        $to = array_filter($this->http->recorded(), static fn (HttpRequest $request): bool => parse_url($request->url, PHP_URL_HOST) === $host);

        return array_values(array_map(static fn (HttpRequest $request): string => $request->method . ' ' . parse_url($request->url, PHP_URL_PATH), $to));
    }
}
