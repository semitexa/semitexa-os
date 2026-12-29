<?php

declare(strict_types=1);

namespace Semitexa\Os\Tests\Unit\Handler;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Http\Client\HttpRequest;
use Semitexa\Core\Http\Client\HttpResponse;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Core\Request;
use Semitexa\Core\Session\Session;
use Semitexa\Core\Session\TransientSessionHandler;
use Semitexa\Llm\Application\Service\LlmProviderRegistry;
use Semitexa\Llm\Application\Service\ScriptedProvider;
use Semitexa\Os\Application\Handler\PayloadHandler\ProviderConnectionActHandler;
use Semitexa\Os\Application\Handler\PayloadHandler\ProviderConnectionSaveHandler;
use Semitexa\Os\Application\Handler\PayloadHandler\ProviderModelsHandler;
use Semitexa\Os\Application\Handler\PayloadHandler\ProvidersAppHandler;
use Semitexa\Os\Application\Payload\Request\ProviderConnectionActPayload;
use Semitexa\Os\Application\Payload\Request\ProviderConnectionSavePayload;
use Semitexa\Os\Application\Payload\Request\ProviderModelsPayload;
use Semitexa\Os\Application\Payload\Request\ProvidersAppPayload;
use Semitexa\Os\Application\Resource\Response\ProvidersAppResource;
use Semitexa\Os\Application\Service\ModelConnectionDesk;
use Semitexa\Os\Application\Service\ModelConnectionRequests;
use Semitexa\Os\Application\Service\ModelConnectionsView;
use Semitexa\Os\Application\Service\OsAdminSession;
use Semitexa\Os\Application\Service\OsAuthPolicy;
use Semitexa\Os\Application\Service\OsPreferences;
use Semitexa\Os\Application\Service\OsSkillScope;
use Semitexa\Os\Tests\Fixtures\HasModelConnections;
use Semitexa\Platform\Settings\Domain\Contract\SettingsStoreInterface;
use Semitexa\Platform\User\Application\Service\SecurityJournal;
use Semitexa\Platform\User\Domain\Contract\PlatformUserRepositoryInterface;
use Semitexa\Platform\User\Domain\Enum\SecurityEventKind;
use Semitexa\Platform\User\Domain\Enum\UserRole;
use Semitexa\Platform\User\Domain\Model\PlatformUser;

/**
 * The AI providers window and what it asks for: the server's owner alone, and a key goes in and never comes out.
 *
 * @phpstan-import-type Shown from ModelConnectionsView
 * @phpstan-import-type OfSettings from ModelConnectionsView
 * @phpstan-type Said array{ok?: bool, said?: string, error?: string, errors?: array<string, list<string>>, connections?: list<Shown>, settings?: list<OfSettings>, types?: list<array{name: string, keyIsOptional: bool}>, models?: list<array{name: string, title: string}>|null, tasks?: list<array{route: string, title: string, setting: string, decided: bool}>}
 */
final class ProvidersAppTest extends TestCase
{
    use HasModelConnections;

    private const string KEY = 'made-up-key-of-a-test';
    private const string OTHER_KEY = 'another-made-up-key';

    private ModelConnectionDesk $desk;

    private ModelConnectionsView $view;

    private ModelConnectionRequests $requests;

    private OsAdminSession $admins;

    private SecurityJournal $journal;

    /** @var array<string, PlatformUser> */
    private array $accounts;

    protected function setUp(): void
    {
        foreach (['LLM_BACKEND' => 'gemini', 'LLM_FALLBACK' => '', 'LLM_ROUTE_CHAT' => '', 'LLM_ROUTE_SEO' => '', 'LLM_DECIDER_MODEL' => '', 'LLM_DECIDER_MODEL_GEMINI' => ''] as $name => $value) {
            $this->set($name, $value);
        }
        $this->set('APP_SECRET', 'made-up-secret-of-a-test-one');
        $this->set('APP_SECRET_PREVIOUS', '');
        $this->emptyDatabase();
        $this->orm->getAdapter()->execute('CREATE TABLE platform_user_security_event (id CHAR(32) PRIMARY KEY, user_id VARCHAR(36) NOT NULL, tenant_id VARCHAR(64) NOT NULL,
            kind VARCHAR(32) NOT NULL, at DATETIME NOT NULL, client VARCHAR(64) NOT NULL, detail VARCHAR(1024) NOT NULL)');
        $this->accounts = [
            'boss' => new PlatformUser(id: 'boss', email: 'boss@example.test', passwordHash: 'x', displayName: 'Boss <b>', role: UserRole::Owner),
            'admin' => new PlatformUser(id: 'admin', email: 'admin@example.test', passwordHash: 'x', displayName: 'Admin', tenantId: 'default', role: UserRole::Admin),
        ];
        $users = $this->createStub(PlatformUserRepositoryInterface::class);
        $users->method('findById')->willReturnCallback(fn (string $id): ?PlatformUser => $this->accounts[$id] ?? null);
        $settings = $this->createStub(SettingsStoreInterface::class);

        $this->desk = $this->worker();
        $this->journal = $this->createWithDependencies(SecurityJournal::class, ['orm' => $this->orm]);
        $this->admins = $this->createWithDependencies(OsAdminSession::class, ['users' => $users, 'preferences' => $this->createWithDependencies(OsPreferences::class, ['settings' => $settings])]);
        $this->view = $this->createWithDependencies(ModelConnectionsView::class, ['desk' => $this->desk, 'source' => $this->source, 'providers' => $this->models, 'users' => $users, 'routes' => $this->routes()]);
        $this->requests = $this->createWithDependencies(ModelConnectionRequests::class, [
            'scope' => $this->createWithDependencies(OsSkillScope::class, ['policy' => new OsAuthPolicy(), 'admins' => $this->admins]),
            'admins' => $this->admins, 'view' => $this->view, 'journal' => $this->journal,
        ]);
    }

    protected function tearDown(): void
    {
        $this->orm->shutdown();
        $this->restoreEnvironment();
    }

    #[Test]
    #[TestWith(['admin'])]
    #[TestWith([null])]
    public function nobody_but_the_owner_sees_or_changes_a_connection(?string $who): void
    {
        $this->providersAgree();
        $this->save(['name' => 'Main', 'provider' => 'gemini', 'models' => 'one', 'apiKey' => self::KEY], 'boss');
        $row = $this->rows();
        $this->http->reset();

        $page = $this->open($who);
        self::assertSame([403, true, '{"connections":[],"settings":[],"types":[],"tasks":[]}'], [$page->getStatusCode(), $page->getRenderContext()['refused'], $page->getRenderContext()['data']]);
        $refusal = ['error' => 'Only the server’s owner can see and change these connections.'];
        self::assertSame([403, $refusal], $this->save(['id' => $row[0]['id'], 'name' => 'Theirs', 'provider' => 'gemini', 'models' => 'one', 'apiKey' => self::OTHER_KEY], $who));
        foreach ([ProviderConnectionActPayload::CHECK, ProviderConnectionActPayload::USE, ProviderConnectionActPayload::REMOVE] as $act) {
            self::assertSame([403, $refusal], $this->act($act, (string) $row[0]['id'], 1, $who));
        }
        self::assertSame([403, $refusal], $this->ask(['id' => $row[0]['id'], 'revision' => 1, 'provider' => 'gemini'], $who));
        self::assertSame([$row, []], [$this->rows(), $this->http->recorded()]);
    }

    #[Test]
    public function the_owner_adds_changes_uses_and_removes_and_the_journal_says_each_without_the_key(): void
    {
        $this->providersAgree();
        [$status, $said] = $this->save(['name' => 'Main', 'provider' => 'gemini', 'models' => "one\n two \n\none", 'apiKey' => self::KEY], 'boss');
        self::assertSame([200, true, '“Main” is connected.'], [$status, $said['ok'] ?? null, $said['said'] ?? null]);
        [$main] = self::shown($said);
        self::assertSame(['Main', 'gemini', 'Google Gemini', '', ['one', 'two'], true, false], [$main['name'], $main['provider'], $main['title'], $main['address'], $main['models'], $main['inUse'], $main['broken']]);
        self::assertMatchesRegularExpression('/^The key was set .+ by Boss <b>\.$/', $main['key']);

        usleep(1100); // two connections of one millisecond are listed in no order
        $second = $this->save(['name' => 'Second', 'provider' => 'anthropic', 'models' => 'claude', 'apiKey' => self::KEY], 'boss')[1];
        self::assertSame([['Main', true], ['Second', false]], array_map(static fn (array $one): array => [$one['name'], $one['inUse']], self::shown($second)));
        $id = self::shown($second)[1]['id'];
        self::assertSame('The provider accepts the key and knows the models. Whether the account has credit left, a check does not always show.', $this->act(ProviderConnectionActPayload::CHECK, $id, 0, 'boss')[1]['said'] ?? null);
        self::assertSame(['Second', 'Main'], array_column(self::shown($this->act(ProviderConnectionActPayload::USE, $id, 0, 'boss')[1]), 'name'));
        $this->save(['id' => $main['id'], 'revision' => $main['revision'], 'name' => 'First', 'provider' => 'gemini', 'models' => "one\ntwo", 'apiKey' => ''], 'boss');
        $this->save(['id' => $main['id'], 'revision' => self::shown($this->page('boss'))[1]['revision'], 'name' => 'First', 'provider' => 'gemini', 'models' => 'one', 'apiKey' => self::OTHER_KEY], 'boss');
        self::assertSame(['First'], array_column(self::shown($this->act(ProviderConnectionActPayload::REMOVE, $id, self::shown($this->page('boss'))[0]['revision'], 'boss')[1]), 'name'));

        $events = $this->journal->of('boss');
        self::assertSame([
            ['added', 'Main', 'gemini'], ['added', 'Second', 'anthropic'], ['used', 'Second', 'anthropic'],
            ['changed', 'First', 'gemini'], ['key_changed', 'First', 'gemini'], ['removed', 'Second', 'anthropic'],
        ], $this->journaled());
        self::assertSame([SecurityEventKind::ModelConnection], array_values(array_unique(array_column($events, 'kind'), SORT_REGULAR)));
    }

    /** The list was empty while the assistant answered by a key of .env, and the owner took it that nothing is connected. */
    #[Test]
    public function a_provider_of_the_server_s_settings_is_listed_until_a_connection_answers_instead(): void
    {
        $this->providersAgree();
        $ofSettings = ['name' => 'gemini', 'title' => 'Google Gemini', 'address' => 'https://gemini.settings.test', 'models' => ['model-of-settings'], 'inUse' => true, 'said' => 'From the server’s settings.', 'replace' => 'gemini'];
        $page = $this->page('boss');
        self::assertSame([[], [$ofSettings]], [$page['connections'] ?? null, $page['settings'] ?? null]);
        self::assertSame([], $this->http->recorded(), 'nobody is asked to show it');

        [, $said] = $this->save(['name' => 'Main', 'provider' => 'gemini', 'models' => 'one', 'apiKey' => self::KEY], 'boss');
        $replaced = ['inUse' => false, 'said' => 'From the server’s settings. Not used: a connection answers instead.', 'replace' => ''] + $ofSettings;
        ksort($replaced);
        $told = $said['settings'][0] ?? [];
        ksort($told);
        self::assertSame($replaced, $told);

        [$main] = self::shown($said);
        self::assertSame([$ofSettings], $this->act(ProviderConnectionActPayload::REMOVE, $main['id'], $main['revision'], 'boss')[1]['settings'] ?? null);
        $all = json_encode([$page, $said], JSON_THROW_ON_ERROR);
        self::assertStringContainsString('model-of-settings', $all);
        self::assertStringNotContainsString(self::KEY_OF_SETTINGS, $all);
    }

    /** @return iterable<string, array{array<string, string>, array<string, string>, list<array{string, bool, string, string}>}> */
    public static function settings(): iterable
    {
        yield 'none' => [['LLM_BACKEND' => '', 'LLM_BASE_URL' => '', 'LLM_MODEL' => ''], [], []];
        yield 'one with a reserve' => [['LLM_FALLBACK' => 'anthropic'], [], [
            ['gemini', true, 'From the server’s settings.', 'gemini'],
            ['anthropic', false, 'From the server’s settings. Asked when the one in use does not answer.', 'anthropic'],
        ]];
        yield 'one without its key' => [[], ['gemini' => 'apiKey'], [['gemini', false, 'From the server’s settings. Not used: GEMINI_API_KEY is empty there.', 'gemini']]];
        yield 'one without a model to answer by' => [['LLM_BACKEND' => 'openai_compatible', 'LLM_DECIDER_MODEL' => 'cheap'], ['openai_compatible' => 'model'], [
            ['openai_compatible', true, 'From the server’s settings. OPENAI_COMPATIBLE_MODEL is empty there, so it only picks tools and does not answer.', 'openai_compatible'],
        ]];
        yield 'an Ollama beside the application is connected by its address' => [['LLM_BACKEND' => 'local'], [], [['local', true, 'From the server’s settings.', 'remote_ollama']]];
        yield 'one of another package' => [['LLM_BACKEND' => 'acme'], [], [['acme', true, 'From the server’s settings.', 'acme']]];
        yield 'another one for a task' => [['LLM_ROUTE_SEO' => 'anthropic'], [], [
            ['gemini', true, 'From the server’s settings.', 'gemini'], ['anthropic', true, 'From the server’s settings.', 'anthropic'],
        ]];
    }

    /**
     * @param array<string, string> $env
     * @param array<string, string> $empty provider => what it lacks
     * @param list<array{string, bool, string, string}> $expected
     */
    #[Test]
    #[DataProvider('settings')]
    public function each_provider_of_the_settings_says_whether_it_is_asked_and_what_can_take_its_place(array $env, array $empty, array $expected): void
    {
        foreach ($env as $name => $value) {
            $this->set($name, $value);
        }
        foreach ($empty as $name => $property) {
            $provider = $this->models->provider($name);
            new \ReflectionProperty($provider, $property)->setValue($provider, '');
        }

        $settings = $this->page('boss')['settings'] ?? null;
        self::assertIsArray($settings);
        self::assertSame($expected, array_map(static fn (array $one): array => [$one['name'], $one['inUse'], $one['said'], $one['replace']], $settings));
    }

    /** A kind that no installed package connects is shown, and there is nothing to press. */
    #[Test]
    public function a_provider_that_cannot_be_connected_offers_nothing_in_its_place(): void
    {
        $this->set('LLM_BACKEND', 'scripted');
        $registry = new \ReflectionProperty($this->models, 'providers');
        $registry->setValue($this->models, LlmProviderRegistry::of(['scripted' => new ScriptedProvider([])]));

        self::assertSame([['scripted', '']], array_map(static fn (array $one): array => [$one['name'], $one['replace']], $this->page('boss')['settings'] ?? []));
    }

    #[Test]
    public function a_task_is_given_a_model_of_its_own(): void
    {
        $this->providersAgree();
        $form = ['name' => 'Main', 'provider' => 'gemini', 'models' => "one\ntwo", 'apiKey' => self::KEY];

        self::assertSame([['route' => 'seo', 'title' => 'Texts for search engines', 'setting' => '', 'decided' => false], ['route' => 'chat', 'title' => 'The chat', 'setting' => '', 'decided' => false]], $this->page('boss')['tasks'] ?? null);
        $why = '“three” is chosen for a task and is not among the models of this connection.';
        self::assertSame([422, ['error' => $why, 'errors' => ['routes' => [$why]]]], $this->save(['routes' => ['seo' => 'three']] + $form, 'boss'));

        [$status, $said] = $this->save(['routes' => ['chat' => ' two ', 'seo' => '', 'no-such-task' => 'two', 7 => 'two']] + $form, 'boss');
        [$main] = self::shown($said);
        self::assertSame([200, ['chat' => 'two']], [$status, $main['routes']]);

        // A window opened before there were tasks says nothing of them.
        [, $said] = $this->save(['id' => $main['id'], 'revision' => $main['revision'], 'name' => 'Renamed', 'apiKey' => ''] + $form, 'boss');
        self::assertSame(['Renamed' => ['chat' => 'two']], array_column(self::shown($said), 'routes', 'name'));
        self::assertSame(self::shown($said), $this->page('boss')['connections'] ?? null);

        // What stands in the table for a model that is not there any more is nobody's model, and is not shown as one.
        $this->orm->getAdapter()->execute('UPDATE os_model_connection SET routes = :routes', ['routes' => '{"chat":"three","seo":"one"}']);
        self::assertSame([['seo' => 'one']], array_column(self::shown($this->page('boss')), 'routes'));
    }

    #[Test]
    public function a_provider_another_package_brings_is_offered_and_connected_as_the_rest_are(): void
    {
        $this->providersAgree();
        $offered = $this->open('boss')->getRenderContext()['data'] ?? null;
        self::assertIsString($offered);
        self::assertStringContainsString('{"name":"acme","title":"Acme AI","address":"https://api.acme.test/v1","model":"medium","needsKey":true', $offered);

        [$status, $said] = $this->save(['name' => 'Theirs', 'provider' => 'acme', 'models' => 'large', 'apiKey' => self::KEY], 'boss');

        [$theirs] = self::shown($said);
        self::assertSame([200, 'Acme AI', ['large'], true], [$status, $theirs['title'], $theirs['models'], $theirs['inUse']]);
    }

    /** The form offers a field for the key of such a kind, and the card a key to change only when there is one. */
    #[Test]
    public function a_kind_whose_key_is_optional_is_connected_with_a_key_and_without(): void
    {
        $this->providersAgree();
        $form = ['provider' => 'openai_compatible', 'models' => 'one'];

        $types = array_column($this->page('boss')['types'] ?? [], 'keyIsOptional', 'name');
        self::assertSame([true, false], [$types['openai_compatible'] ?? null, $types['remote_ollama'] ?? null]);

        $this->save(['name' => 'Open', 'address' => 'http://203.0.113.7:8000/v1'] + $form, 'boss');
        [, $said] = $this->save(['name' => 'Keyed', 'address' => 'https://ai.example.com/v1', 'apiKey' => self::KEY] + $form, 'boss');

        $has = array_column(self::shown($said), 'hasKey', 'name'); // by the name: two added in one millisecond stand in no order
        self::assertSame([false, true], [$has['Open'] ?? null, $has['Keyed'] ?? null]);
        $keys = array_column(self::shown($said), 'key', 'name');
        self::assertSame(['Works without a key.', true], [$keys['Open'], str_starts_with($keys['Keyed'], 'The key was set ')]);
    }

    #[Test]
    public function what_is_sent_of_the_tasks_is_a_route_and_a_model(): void
    {
        $payload = new ProviderConnectionSavePayload();
        $payload->setRoutes(['one', 'chat' => ['two'], 'seo' => ' two ']);

        self::assertSame(['seo' => 'two'], $payload->getRoutes());
    }

    /** An owner had to know the names by heart, and took the one in grey for all there is. */
    #[Test]
    public function the_models_of_a_provider_are_asked_for_with_the_key_that_was_typed(): void
    {
        $this->http = $this->http->when('GET', '#/models\?#', HttpResponse::make(200, '{"data":[{"id":"claude-a","display_name":"Claude A"},{"id":"claude-b"}]}'));

        self::assertSame([200, ['ok' => true, 'models' => [['name' => 'claude-a', 'title' => 'Claude A'], ['name' => 'claude-b', 'title' => '']]]], $this->ask(['provider' => 'anthropic', 'apiKey' => self::KEY], 'boss'));
        self::assertSame([['https://api.anthropic.com/v1/models?limit=1000', self::KEY]], $this->asks('x-api-key'));
        self::assertSame([[], []], [$this->rows(), $this->journaled()], 'a question changes nothing');
    }

    #[Test]
    public function the_stored_key_asks_for_the_models_of_its_own_provider_and_address_alone(): void
    {
        $this->providersAgree();
        [$main] = self::shown($this->save(['name' => 'Main', 'provider' => 'gemini', 'address' => 'https://one.test', 'models' => 'one', 'apiKey' => self::KEY], 'boss')[1]);
        $this->http->reset();
        $this->http = $this->http->when('GET', '#/models\?#', HttpResponse::make(200, '{"models":[]}'));
        $stored = ['id' => $main['id'], 'revision' => $main['revision'], 'provider' => 'gemini', 'address' => 'https://one.test/'];

        self::assertSame([200, ['ok' => true, 'models' => []]], $this->ask($stored, 'boss'));
        self::assertSame([['https://one.test/models?pageSize=1000', self::KEY]], $this->asks('x-goog-api-key'));
        $why = 'The stored key was given for another provider or address, and is sent nowhere else. Paste the key for this one.';
        foreach ([['address' => 'https://two.test'], ['provider' => 'anthropic'], ['address' => '']] as $other) {
            self::assertSame([422, $why], self::why($this->ask($other + $stored, 'boss')), json_encode($other, JSON_THROW_ON_ERROR));
        }
        self::assertSame([409, 'This connection was changed meanwhile, so nothing was done. The list shows what it is now.'], self::why($this->ask(['revision' => 7] + $stored, 'boss')));
        self::assertCount(1, $this->http->recorded(), 'nobody else is asked');
    }

    /** @return iterable<string, array{array<string, string>, int, string, int, list<array{name: string, title: string}>|string|null}> */
    public static function lists(): iterable
    {
        $gemini = ['provider' => 'gemini', 'apiKey' => self::KEY];
        $own = ['provider' => 'openai_compatible', 'address' => 'https://own.test/v1'];
        yield 'a key that is refused' => [$gemini, 400, '{"error":{"message":"API key not valid: ' . self::KEY . '","details":[{"reason":"API_KEY_INVALID"}]}}', 422, 'The provider does not accept this key.'];
        yield 'no key where one is asked for' => [$own, 401, '{}', 422, 'Paste the provider’s API key.'];
        yield 'a server that has no list' => [$own, 404, '{}', 200, null];
        yield 'a server that needs no key' => [$own, 200, '{"data":[{"id":"one"}]}', 200, [['name' => 'one', 'title' => '']]];
        yield 'something else at the address' => [$own, 200, '<p>Hello</p>', 422, 'Something answers at this address, but not as this provider does.'];
        yield 'an Ollama server behind a sign-in' => [['provider' => 'remote_ollama', 'address' => 'https://own.test', 'apiKey' => self::KEY], 401, '{}', 422, 'A key is asked for at this address, and a connection of this kind has none.'];
        yield 'a provider that gives no list' => [['provider' => 'acme', 'apiKey' => self::KEY], 500, '', 200, null];
    }

    /**
     * @param array<string, string> $form
     * @param list<array{name: string, title: string}>|string|null $said
     */
    #[Test]
    #[DataProvider('lists')]
    public function what_a_provider_says_of_its_models_is_passed_on(array $form, int $answers, string $body, int $status, array|string|null $said): void
    {
        $this->http = $this->http->when('GET', '#.#', HttpResponse::make($answers, $body));

        $log = $this->written(function () use ($form, &$given): void { $given = $this->ask($form, 'boss'); });
        /** @var array{int, Said} $given */
        self::assertSame(is_string($said) ? [$status, $said] : [$status, ['ok' => true, 'models' => $said]], is_string($said) ? self::why($given) : $given);
        $all = $log . json_encode($given, JSON_THROW_ON_ERROR);
        self::assertStringContainsString('{', $all);
        self::assertStringNotContainsString(self::KEY, $all);
    }

    /** @return iterable<string, array{array<string, string>, string, string}> */
    public static function questions(): iterable
    {
        yield 'no key' => [['provider' => 'gemini'], 'apiKey', 'Paste the provider’s API key.'];
        yield 'a key over http' => [['provider' => 'gemini', 'address' => 'http://93.184.216.34', 'apiKey' => self::KEY], 'address', 'A key goes outside your network only over https://. This address is http://.'];
        yield 'an address no key may go to' => [['provider' => 'gemini', 'address' => 'http://93.184.216.34'], 'address', 'A key goes outside your network only over https://. This address is http://.'];
        yield 'no address' => [['provider' => 'openai_compatible', 'apiKey' => self::KEY], 'address', 'This provider needs an address: where does it answer?'];
        yield 'not an address' => [['provider' => 'gemini', 'address' => 'file:///etc/passwd', 'apiKey' => self::KEY], 'address', 'This is not a web address. It looks like https://ai.example.com/v1.'];
        yield 'nobody we know' => [['provider' => 'nobody', 'apiKey' => self::KEY], 'provider', 'This provider cannot be connected here.'];
    }

    /** @param array<string, string> $form */
    #[Test]
    #[DataProvider('questions')]
    public function nobody_is_asked_for_models_where_a_connection_could_not_be_made(array $form, string $field, string $why): void
    {
        [$status, $said] = $this->ask($form, 'boss');

        self::assertSame([422, [$field => [$why]], []], [$status, $said['errors'] ?? null, $this->http->recorded()]);
    }

    #[Test]
    public function what_cannot_be_a_key_asks_nobody_and_is_not_said_back(): void
    {
        self::assertSame([[], []], [$this->question(['apiKey' => ' ' . self::KEY . "\n"])->validate(), $this->question([])->validate()]);
        foreach (["one\ntwo", 'one two', 'ключ', str_repeat('a', 1001)] as $wrong) {
            self::assertSame(['apiKey' => ['This is not a key: it has spaces or signs that no key has.']], $this->question(['apiKey' => $wrong])->validate());
        }
    }

    /** The one place a key could come back by is an answer; every one of them is looked through, those that refuse too. */
    #[Test]
    public function no_answer_and_no_page_holds_the_key(): void
    {
        $this->providersAgree();
        $answers = [];
        $answers['added'] = $this->save(['name' => 'Main', 'provider' => 'gemini', 'models' => 'one', 'apiKey' => self::KEY], 'boss');
        [['id' => $id, 'revision' => $revision]] = self::shown($answers['added'][1]);
        $answers['checked'] = $this->act(ProviderConnectionActPayload::CHECK, $id, 0, 'boss');
        $answers['renamed'] = $this->save(['id' => $id, 'revision' => $revision, 'name' => 'Other', 'provider' => 'gemini', 'models' => 'one', 'apiKey' => ''], 'boss');
        $answers['too late'] = $this->save(['id' => $id, 'revision' => $revision, 'name' => 'Late', 'provider' => 'gemini', 'models' => 'one', 'apiKey' => self::KEY], 'boss');
        $answers['gone'] = $this->act(ProviderConnectionActPayload::REMOVE, 'nothing', 1, 'boss');
        $answers['in the open'] = $this->save(['name' => 'Open', 'provider' => 'gemini', 'address' => 'http://ai.example.com', 'models' => 'one', 'apiKey' => self::KEY], 'boss');
        $this->http->reset();
        $this->http->queue(HttpResponse::make(401, '{"error":{"message":"API key not valid: ' . self::KEY . '"}}'));
        $answers['refused'] = $this->save(['name' => 'Third', 'provider' => 'gemini', 'models' => 'one', 'apiKey' => self::KEY], 'boss');
        $payload = $this->payload(['name' => 'Bad', 'provider' => 'gemini', 'models' => 'one', 'apiKey' => self::KEY . ' and more']);
        $answers['not a key'] = [422, $payload->validate()];
        $answers['the page'] = [200, $this->page('boss')];

        self::assertSame(
            ['added' => 200, 'checked' => 200, 'renamed' => 200, 'too late' => 409, 'gone' => 404, 'in the open' => 422, 'refused' => 422, 'not a key' => 422, 'the page' => 200],
            array_map(static fn (array $answer): int => $answer[0], $answers),
        );
        self::assertSame(['apiKey' => ['This is not a key: it has spaces or signs that no key has.']], $payload->validate());
        self::assertSame(['apiKey' => ['The provider does not accept this key.']], $answers['refused'][1]['errors'] ?? null);
        self::assertSame(['address' => ['A key goes outside your network only over https://. This address is http://.']], $answers['in the open'][1]['errors'] ?? null);
        self::assertSame([], array_keys(array_filter($answers, static fn (array $answer): bool => str_contains(json_encode($answer, JSON_THROW_ON_ERROR), self::KEY))));
        self::assertSame([['added', 'Main', 'gemini'], ['changed', 'Other', 'gemini']], $this->journaled());
        self::assertSame(0, substr_count(json_encode($this->journal->of('boss'), JSON_THROW_ON_ERROR), self::KEY));
    }

    /** It is done by then, and what was done has to be somewhere. */
    #[Test]
    public function a_change_the_journal_did_not_take_is_in_the_log(): void
    {
        $this->providersAgree();
        $form = ['provider' => 'gemini', 'models' => 'one', 'apiKey' => self::KEY];
        $answer = null;
        $written = $this->written(function () use ($form, &$answer): void {
            $this->save(['name' => 'In the journal'] + $form, 'boss');
            $this->orm->getAdapter()->execute('DROP TABLE platform_user_security_event');
            $answer = $this->save(['name' => 'Main'] + $form, 'boss');
        });

        self::assertSame([200, '“Main” is connected.'], [$answer[0] ?? null, $answer[1]['said'] ?? null]);
        self::assertSame(1, substr_count($written, 'A connection to a model provider was changed, and the journal could not be written account=boss did=added name=Main provider=gemini'), $written);
        self::assertSame([1, 0], [substr_count($written, 'was changed, and the journal could not be written'), substr_count($written, self::KEY)], $written);
    }

    /** "Accepts the key" would be said of a key there is not. */
    #[Test]
    public function a_check_without_a_key_says_nothing_of_one(): void
    {
        $this->providersAgree();
        [$home] = self::shown($this->save(['name' => 'At home', 'provider' => 'remote_ollama', 'address' => 'http://203.0.113.7:11434', 'models' => 'gemma4:e2b', 'apiKey' => ''], 'boss')[1]);

        self::assertSame(['Works without a key.', 'The provider answers and has the models.'], [$home['key'], $this->act(ProviderConnectionActPayload::CHECK, $home['id'], 0, 'boss')[1]['said'] ?? null]);
    }

    /** What the window showed is not what there is any more: the answer brings what there is. */
    #[Test]
    public function a_change_that_came_too_late_is_shown_what_there_is(): void
    {
        $this->providersAgree();
        [$seen] = self::shown($this->save(['name' => 'Main', 'provider' => 'gemini', 'models' => 'one', 'apiKey' => self::KEY], 'boss')[1]);
        $this->save(['id' => $seen['id'], 'revision' => $seen['revision'], 'name' => 'Theirs', 'provider' => 'gemini', 'models' => 'one', 'apiKey' => ''], 'boss');

        [$status, $said] = $this->save(['id' => $seen['id'], 'revision' => $seen['revision'], 'name' => 'Mine', 'provider' => 'gemini', 'models' => 'one', 'apiKey' => ''], 'boss');
        self::assertSame([409, 'This connection was changed meanwhile, so nothing was done. The list shows what it is now.', ['Theirs']], [$status, $said['error'] ?? null, array_column(self::shown($said), 'name')]);

        [['revision' => $now]] = self::shown($said);
        self::assertSame([409, 200], [$this->act(ProviderConnectionActPayload::USE, $seen['id'], $seen['revision'], 'boss')[0], $this->act(ProviderConnectionActPayload::USE, $seen['id'], $now, 'boss')[0]]);

        [$status, $said] = $this->act(ProviderConnectionActPayload::USE, 'nothing', 0, 'boss');
        self::assertSame([404, 'This connection is not there any more.', ['Theirs']], [$status, $said['error'] ?? null, array_column(self::shown($said), 'name')]);
    }

    /** Also to a window that was opened before: until then it shows a key that can be kept. */
    #[Test]
    public function a_key_that_does_not_open_is_said_on_its_card(): void
    {
        $this->providersAgree();
        [$main] = self::shown($this->save(['name' => 'Main', 'provider' => 'gemini', 'models' => 'one', 'apiKey' => self::KEY], 'boss')[1]);
        $this->set('APP_SECRET', 'made-up-secret-of-a-test-two');
        $why = 'The stored key cannot be read: the server’s secret has changed. Paste the key again.';

        [$card] = self::shown($this->page('boss'));
        $answers = [
            $this->act(ProviderConnectionActPayload::CHECK, $main['id'], $main['revision'], 'boss'),
            $this->act(ProviderConnectionActPayload::USE, $main['id'], $main['revision'], 'boss'),
            $this->save(['id' => $main['id'], 'revision' => $main['revision'], 'name' => 'Renamed', 'provider' => 'gemini', 'models' => 'one', 'apiKey' => ''], 'boss'),
        ];

        self::assertSame([false, true, $why], [$main['broken'], $card['broken'], $card['key']]);
        self::assertSame(array_fill(0, 3, [422, ['error' => $why, 'errors' => ['apiKey' => [$why]], 'connections' => [$card], 'settings' => $this->page('boss')['settings'] ?? null]]), $answers);
    }

    /** @return iterable<string, array{array<string, string>, array<string, list<string>>}> */
    public static function forms(): iterable
    {
        $good = ['name' => 'Main', 'provider' => 'gemini', 'models' => 'one', 'apiKey' => self::KEY];
        yield 'good' => [$good, []];
        yield 'nothing' => [[], ['name' => ['Give the connection a name.'], 'models' => ['Name at least one model.']]];
        yield 'a long name' => [['name' => str_repeat('ї', 61)] + $good, ['name' => ['The name is longer than 60 characters.']]];
        yield 'a name that just fits' => [['name' => str_repeat('ї', 60)] + $good, []];
        yield 'eleven models' => [['models' => implode("\n", range(1, 11))] + $good, ['models' => ['More than 10 models. Keep the ones you use.']]];
        yield 'two words for a model' => [['models' => 'gemini flash'] + $good, ['models' => ['“gemini flash” cannot be a model’s name.']]];
        yield 'a key of two lines' => [['apiKey' => "one\ntwo"] + $good, ['apiKey' => ['This is not a key: it has spaces or signs that no key has.']]];
    }

    /**
     * @param array<string, string> $form
     * @param array<string, list<string>> $errors
     */
    #[Test]
    #[DataProvider('forms')]
    public function what_is_typed_is_looked_at_before_anybody_is_asked(array $form, array $errors): void
    {
        self::assertSame($errors, $this->payload($form)->validate());
    }

    #[Test]
    public function a_request_for_something_else_is_refused(): void
    {
        $payload = new ProviderConnectionActPayload();
        $payload->setAct('delete-all');

        self::assertSame(['act' => ['There is no such action here: open the window again.']], $payload->validate());
    }

    private function session(?string $who): Session
    {
        $session = new Session(str_repeat('a', 32), new TransientSessionHandler(), 's');
        if ($who !== null) {
            $this->admins->signIn($session, $this->accounts[$who], 'Firefox on Linux');
        }

        return $session;
    }

    private function open(?string $who): ProvidersAppResource
    {
        $handler = $this->createWithDependencies(ProvidersAppHandler::class, ['session' => $this->session($who), 'requests' => $this->requests, 'view' => $this->view]);

        return $handler->handle(new ProvidersAppPayload(), new ProvidersAppResource());
    }

    /** @return Said what the page is given */
    private function page(string $who): array
    {
        $page = $this->open($who);
        self::assertSame('no-store', $page->getHeaders()['Cache-Control'] ?? null);
        $data = $page->getRenderContext()['data'] ?? null;
        self::assertIsString($data);

        return self::decoded($data);
    }

    /** @param array<string, mixed> $form */
    private function payload(array $form): ProviderConnectionSavePayload
    {
        $payload = new ProviderConnectionSavePayload();
        foreach ($form as $field => $value) {
            $payload->{'set' . ucfirst($field)}($value);
        }

        return $payload;
    }

    /**
     * @param array<string, mixed> $form
     * @return array{int, Said} status and body
     */
    private function save(array $form, ?string $who): array
    {
        $handler = $this->createWithDependencies(ProviderConnectionSaveHandler::class, $this->asked($who));

        return self::answered($handler->handle($this->payload($form), new ResourceResponse()));
    }

    /** @return array{int, Said} */
    private function act(string $act, string $id, int $revision, ?string $who): array
    {
        $payload = new ProviderConnectionActPayload();
        $payload->setAct($act);
        $payload->setId($id);
        $payload->setRevision($revision);
        $handler = $this->createWithDependencies(ProviderConnectionActHandler::class, $this->asked($who));

        return self::answered($handler->handle($payload, new ResourceResponse()));
    }

    /** @param array<string, mixed> $form */
    private function question(array $form): ProviderModelsPayload
    {
        $payload = new ProviderModelsPayload();
        foreach ($form as $field => $value) {
            $payload->{'set' . ucfirst($field)}($value);
        }

        return $payload;
    }

    /**
     * @param array<string, mixed> $form
     * @return array{int, Said}
     */
    private function ask(array $form, ?string $who): array
    {
        $handler = $this->createWithDependencies(ProviderModelsHandler::class, ['session' => $this->session($who), 'requests' => $this->requests, 'desk' => $this->desk]);

        return self::answered($handler->handle($this->question($form), new ResourceResponse()));
    }

    /**
     * @param array{int, Said} $answer
     * @return array{int, string|null}
     */
    private static function why(array $answer): array
    {
        return [$answer[0], $answer[1]['error'] ?? null];
    }

    /** @return list<array{string, string}> the address of each question to a provider, and the key it went with */
    private function asks(string $header): array
    {
        return array_map(static fn (HttpRequest $one): array => [$one->url, (string) $one->header($header)], $this->http->recorded());
    }

    /** @return array<string, object> */
    private function asked(?string $who): array
    {
        return ['session' => $this->session($who), 'request' => new Request('POST', '/os/app/providers/save', [], [], [], [], []), 'requests' => $this->requests, 'desk' => $this->desk];
    }

    /** @return array{int, Said} */
    private static function answered(ResourceResponse $response): array
    {
        self::assertSame('no-store', $response->getHeaders()['Cache-Control'] ?? null);

        return [$response->getStatusCode(), self::decoded($response->getContent())];
    }

    /** @return Said */
    private static function decoded(string $json): array
    {
        /** @var Said $said */
        $said = json_decode($json, true, 16, JSON_THROW_ON_ERROR);

        return $said;
    }

    /**
     * @param Said $said
     * @return list<Shown> the cards it brings
     */
    private static function shown(array $said): array
    {
        return $said['connections'] ?? self::fail('The answer brings no connections.');
    }

    /** @return list<array{string, string, string}> what was done, with which connection, of which provider, oldest first */
    private function journaled(): array
    {
        /** @var list<array{kind: string, detail: string}> $rows */
        $rows = $this->orm->getAdapter()->execute('SELECT kind, detail FROM platform_user_security_event ORDER BY rowid')->fetchAll();

        return array_map(static function (array $row): array {
            /** @var array{did: string, name: string, provider: string} $detail */
            $detail = json_decode($row['detail'], true, 4, JSON_THROW_ON_ERROR);
            self::assertSame(['model_connection', ['did', 'name', 'provider']], [$row['kind'], array_keys($detail)]);

            return array_values($detail);
        }, $rows);
    }
}
