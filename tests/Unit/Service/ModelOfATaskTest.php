<?php

declare(strict_types=1);

namespace Semitexa\Os\Tests\Unit\Service;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Semitexa\Assistant\Application\Service\ConversationSummarizer;
use Semitexa\Assistant\Application\Service\PersonaRegistry;
use Semitexa\Assistant\Application\Service\TenantSkillScope;
use Semitexa\Assistant\Domain\Model\SkillScope;
use Semitexa\Core\Discovery\ClassDiscovery;
use Semitexa\Core\Http\Client\HttpCallOptions;
use Semitexa\Core\Http\Client\HttpRequest;
use Semitexa\Core\Http\Client\HttpResponse;
use Semitexa\Llm\Attribute\AsksLlmRoute;
use Semitexa\Llm\Domain\Contract\LlmProviderInterface;
use Semitexa\Llm\Domain\Model\LlmRequest;
use Semitexa\Os\Application\Console\Command\DesignSkinCommand;
use Semitexa\Os\Application\Console\Command\OsWeaveCommand;
use Semitexa\Os\Application\Service\ConversationMemory;
use Semitexa\Os\Application\Service\ModelConnections;
use Semitexa\Os\Application\Service\OsGraph;
use Semitexa\Os\Application\Service\OsPreferences;
use Semitexa\Os\Application\Service\SkillLoopRunner;
use Semitexa\Os\Application\Service\Weaver;
use Semitexa\Os\Domain\Model\ModelConnection;
use Semitexa\Os\Tests\Fixtures\HasAnOsChat;
use Semitexa\Os\Tests\Fixtures\HasModelConnections;
use Semitexa\Platform\Settings\Domain\Contract\SettingsStoreInterface;
use Semitexa\Prompt\Application\Service\PromptRegistry;
use Semitexa\Weave\Domain\Contract\GraphStoreInterface;
use Semitexa\Weave\Domain\Enum\NodeKind;
use Semitexa\Weave\Domain\Model\Node;
use Symfony\Component\Console\Tester\CommandTester;

/** Whoever asks a model in the console names the task, and gets the model that was chosen for it. */
final class ModelOfATaskTest extends TestCase
{
    use HasAnOsChat;
    use HasModelConnections;

    private string $cursor = '';

    protected function setUp(): void
    {
        $this->set('LLM_BACKEND', 'gemini');
        $this->set('APP_SECRET', 'made-up-secret-of-a-test-one');
        $this->set('APP_SECRET_PREVIOUS', '');
        $this->emptyDatabase();
        $this->tasks = ['chat' => 'The chat', 'workspace' => 'The workspace'];
        $this->providersAgree();
        $this->worker()->save(
            new ModelConnection(id: '', site: ModelConnections::PLATFORM, name: 'Main', provider: 'gemini', address: '', models: ['main', 'for-the-chat', 'for-the-workspace']),
            'made-up-key-of-a-test',
            '',
            new \DateTimeImmutable(),
            ['chat' => 'for-the-chat', 'workspace' => 'for-the-workspace'],
        );
        $this->http->reset();
        $this->providersAgree();
    }

    protected function tearDown(): void
    {
        $this->orm->shutdown();
        $this->restoreEnvironment();
    }

    #[Test]
    public function the_chat_and_the_colours_it_picks_are_asked_of_the_chats_model(): void
    {
        self::assertSame('for-the-chat', $this->createWithDependencies(SkillLoopRunner::class, ['providers' => $this->models])->provider()->model());

        $command = $this->createWithDependencies(DesignSkinCommand::class, ['llm' => $this->models]);
        new \ReflectionMethod($command, 'seedFromModel')->invoke($command, 'a sunset');
        self::assertSame(['for-the-chat'], $this->answeredBy());
    }

    #[Test]
    public function what_was_said_is_added_to_the_workspace_by_the_model_of_the_workspace(): void
    {
        $weaver = $this->weaver();

        self::assertSame('unparseable', $weaver->weave(ignoreIdleGate: true)['status'], 'the model said hi');
        self::assertSame(['for-the-workspace'], $this->answeredBy());
    }

    /** What the reserve said was no graph, the batch counted as done, and the model of the workspace never got it (review, os#102). */
    #[Test]
    public function a_batch_a_reserve_makes_no_graph_of_waits_for_the_model_of_the_workspace(): void
    {
        $this->set('LLM_FALLBACK', 'anthropic');
        $weaver = $this->weaver();
        $weave = fn (): array => [$weaver->weave(ignoreIdleGate: true)['status'], $this->cursor !== ''];

        $this->firstSays(503);
        self::assertSame([['llm-reserve-unparseable', false], ['llm-unreachable', false]], [$weave(), $weave()]);
        $this->saidBefore(['She starts on Monday.']);
        self::assertSame(['llm-unreachable', false], $weave(), 'with one more turn it is the same batch');
        self::assertSame(['for-the-workspace', 'https://anthropic.settings.test/messages'], $this->answeredBy(), 'the reserve is asked for a batch once');

        $this->firstSays(200, '{"entities":[],"relations":[]}');
        self::assertSame(['woven', true], $weave());
        self::assertSame(['for-the-workspace'], $this->answeredBy());

        // The next one is anybody's again; and what the first one makes nothing of is passed over, as with no reserve behind it.
        $this->saidBefore(['Boris joined it.']);
        $this->firstSays(503);
        self::assertSame('llm-reserve-unparseable', $weave()[0]);
        $this->firstSays(200);
        self::assertSame(['unparseable', 'idle'], [$weave()[0], $weave()[0]]);
        self::assertSame([], new \ReflectionProperty(Weaver::class, 'leftByReserve')->getValue($weaver), 'nothing is kept of a batch that is done');
    }

    /** One weaver goes through the sites of the server in turn; each has its own conversation, and here nothing of either is woven yet. */
    #[Test]
    public function what_a_reserve_left_on_one_site_changes_nothing_on_another(): void
    {
        $this->set('LLM_FALLBACK', 'anthropic');
        $weaver = $this->weaver();
        $sites = [$this->conversation, $this->osChat()['conversation']];
        $this->saidBefore(['Boris leads the theatre.']);
        $this->firstSays(503);

        $passes = [];
        foreach ([0, 1, 0, 1] as $site) {
            new \ReflectionProperty(Weaver::class, 'conversation')->setValue($weaver, $sites[$site]);
            $passes[] = [$weaver->weave(ignoreIdleGate: true)['status'], $this->cursor];
        }

        self::assertSame([['llm-reserve-unparseable', ''], ['llm-reserve-unparseable', ''], ['llm-unreachable', ''], ['llm-unreachable', '']], $passes);
    }

    /** Such a pass leaves its batch where it was: with --all the same request went out again and again. */
    #[Test]
    #[TestWith(['', 400, 'llm-failed', 1])]
    #[TestWith(['anthropic', 503, 'llm-reserve-unparseable', 2])]
    #[TestWith(['', 503, 'llm-unreachable', 0])]
    public function weaving_all_of_it_ends_with_a_batch_no_model_makes_a_graph_of(string $reserves, int $status, string $said, int $asked): void
    {
        $this->set('LLM_FALLBACK', $reserves);
        $this->firstSays($status);
        new \ReflectionProperty(OsWeaveCommand::class, 'weaver')->setValue($command = new OsWeaveCommand(), $this->weaver());
        $run = new CommandTester($command);

        self::assertSame(1, $run->execute(['--all' => true]));
        self::assertStringContainsString("pass 1: {$said}", $run->getDisplay());
        self::assertStringContainsString('cursor untouched', $run->getDisplay());
        self::assertSame(['', $asked], [$this->cursor, count($this->answeredBy())]);
    }

    /** A reserve behind the chat's model (LLM_FALLBACK) changes nothing of what that model is asked: its steps, its skills as tools, its time and its words. */
    #[Test]
    public function with_a_reserve_behind_it_the_chats_model_is_asked_as_it_is_alone(): void
    {
        $runner = $this->createWithDependencies(SkillLoopRunner::class, [
            ...$this->osChat(),
            'providers' => $this->models,
            'prefs' => $this->createWithDependencies(OsPreferences::class, ['settings' => $this->createStub(SettingsStoreInterface::class)]),
            'personas' => new PersonaRegistry($this->createStub(ClassDiscovery::class)),
        ]);
        $skills = (new TenantSkillScope())->manifestFor(SkillScope::unrestricted(), SkillLoopRunner::OS_CHANNELS);
        $steps = $bodies = $seconds = [];
        foreach (['', 'anthropic'] as $reserve) {
            $this->set('LLM_FALLBACK', $reserve);
            $this->http->reset();
            $this->providersAgree();
            new \ReflectionMethod($runner, 'plan')->invoke($runner, 'hello', $skills, []);
            $summary = new \ReflectionMethod(ConversationMemory::class, 'summarizing')->invoke(null, $this->models->route('chat'));
            self::assertInstanceOf(LlmProviderInterface::class, $summary);
            $summary->complete(new LlmRequest('Sum it up.', 'hello'));

            $steps[] = new \ReflectionMethod($runner, 'maxAgentSteps')->invoke($runner);
            $bodies[] = array_map(static fn (HttpRequest $request): string => $request->url . ' ' . $request->body, $this->http->recorded());
            $seconds[] = array_map(static fn (HttpCallOptions $options): float => $options->timeout, $this->http->recordedOptions());
        }

        self::assertSame([[5, 5], [[60.0, 60.0], [60.0, 60.0]]], [$steps, $seconds]);
        self::assertSame($bodies[0], $bodies[1]);
        self::assertSame([1, 0], array_map(static fn (string $body): int => substr_count($body, '"functionDeclarations"'), $bodies[1]));
        self::assertSame([0, 1], array_map(static fn (string $body): int => substr_count($body, '"maxOutputTokens":' . new ConversationSummarizer()->maxTokens()), $bodies[1]));
    }

    /** One that is not declared is asked by, and nobody can choose a model for it. */
    #[Test]
    public function every_route_the_console_asks_by_is_declared_and_has_its_words(): void
    {
        $asked = $declared = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 3) . '/src', \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof \SplFileInfo && $file->getExtension() === 'php') {
                $code = (string) file_get_contents($file->getPathname());
                preg_match_all("/->(?:route|deciderRoute)\\('([^']+)'\\)/", $code, $m);
                $asked = [...$asked, ...$m[1]];
                preg_match_all("/#\\[AsksLlmRoute\\('([^']+)', title: '([^']+)'\\)\\]/", $code, $m);
                $declared += array_combine($m[1], $m[2]);
            }
        }
        ksort($declared);
        self::assertSame(['chat', 'workspace'], array_keys($declared));
        self::assertEqualsCanonicalizing(['chat', 'workspace'], array_values(array_unique($asked)));

        $english = (array) json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/src/Application/View/locales/en.json'), true);
        self::assertSame($declared, ['chat' => $english['providers.task.chat'] ?? null, 'workspace' => $english['providers.task.workspace'] ?? null]);
    }

    /** One with a turn to read, and a cursor that is kept. */
    private function weaver(): Weaver
    {
        $chat = $this->osChat();
        $this->saidBefore(['Anna leads the museum project.']);
        $settings = $this->createStub(SettingsStoreInterface::class);
        $settings->method('get')->willReturnCallback(fn (): string => $this->cursor);
        $settings->method('set')->willReturnCallback(function (string $module, string $key, mixed $value): void {
            $this->cursor = is_string($value) ? $value : 'no text';
        });
        $settings->method('claim')->willReturnCallback(function (string $module, string $key, mixed $from, mixed $to): bool {
            $mine = $this->cursor === $from;
            $this->cursor = $mine && is_string($to) ? $to : $this->cursor;

            return $mine;
        });
        $graph = $this->createStub(GraphStoreInterface::class);
        $graph->method('graph')->willReturn(['nodes' => [], 'edges' => []]);
        $graph->method('node')->willReturn(new Node('me', NodeKind::Person, 'You', ['is_self' => true]));
        $whoIAm = $this->createStub(SettingsStoreInterface::class);
        $whoIAm->method('get')->willReturn('me');

        return $this->createWithDependencies(Weaver::class, [
            'providers' => $this->models, 'conversation' => $chat['conversation'], 'settings' => $settings, 'graph' => $graph, 'prompts' => new PromptRegistry(),
            'osGraph' => $this->createWithDependencies(OsGraph::class, ['graph' => $graph, 'settings' => $whoIAm]),
        ]);
    }

    /** What the model that is asked first answers from now on: 400 is a refusal of the request alone, 503 of the whole service. */
    private function firstSays(int $status, string $text = 'hi'): void
    {
        $this->http->reset();
        $answer = HttpResponse::make($status, (string) json_encode(['candidates' => [['content' => ['parts' => [['text' => $text]]]]]]));
        $this->http->when('POST', '#/models/for-the-workspace#', $answer);
        if ($status === 503) {
            $this->http->when('GET', '#/models/for-the-workspace#', $answer);
        }
        $this->providersAgree();
    }

    /** @return list<string> the model of each request for an answer */
    private function answeredBy(): array
    {
        $calls = array_filter($this->http->recorded(), static fn (HttpRequest $request): bool => $request->method === 'POST');

        return array_values(array_map(static fn (HttpRequest $request): string => (string) preg_replace('#^.*/models/([^/:]+):.*$#', '$1', $request->url), $calls));
    }
}
