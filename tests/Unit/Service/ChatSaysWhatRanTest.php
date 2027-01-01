<?php

declare(strict_types=1);

namespace Semitexa\Os\Tests\Unit\Service;

require_once __DIR__ . '/../../Fixtures/HasAnOsChat.php';
require_once __DIR__ . '/../../Fixtures/PlayedModel.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Semitexa\Assistant\Application\Service\PersonaRegistry;
use Semitexa\Assistant\Application\Service\SkillExecutor;
use Semitexa\Assistant\Application\Service\TenantSkillScope;
use Semitexa\Assistant\Domain\Enum\AiArgumentPolicy;
use Semitexa\Assistant\Domain\Enum\AiConfirmationMode;
use Semitexa\Assistant\Domain\Enum\AiExecutionKind;
use Semitexa\Assistant\Domain\Enum\AiRiskLevel;
use Semitexa\Assistant\Domain\Model\ScopedSkillManifest;
use Semitexa\Assistant\Domain\Model\SkillEntry;
use Semitexa\Assistant\Domain\Model\SkillManifest;
use Semitexa\Assistant\Domain\Model\SkillScope;
use Semitexa\Core\Discovery\ClassDiscovery;
use Semitexa\Core\Http\Client\FakeHttpClient;
use Semitexa\Core\Http\Client\HttpResponse;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Core\Tool\ToolCall;
use Semitexa\Core\Tool\ToolInterface;
use Semitexa\Core\Tool\ToolResult;
use Semitexa\Llm\Application\Service\GeminiProvider;
use Semitexa\Llm\Application\Service\LlmProviderResolver;
use Semitexa\Llm\Domain\Model\LlmRequest;
use Semitexa\Llm\Domain\Model\LlmResponse;
use Semitexa\Os\Application\Handler\PayloadHandler\ApproveSkillHandler;
use Semitexa\Os\Application\Handler\PayloadHandler\IntentHandler;
use Semitexa\Os\Application\Handler\PayloadHandler\PipelineHandler;
use Semitexa\Os\Application\Payload\Request\ApprovePipelinePayload;
use Semitexa\Os\Application\Payload\Request\ApproveSkillPayload;
use Semitexa\Os\Application\Payload\Request\IntentPayload;
use Semitexa\Os\Application\Service\OpenDialogStore;
use Semitexa\Os\Application\Service\OsPreferences;
use Semitexa\Os\Application\Service\OsSkillScope;
use Semitexa\Os\Application\Service\SkillLoopRunner;
use Semitexa\Os\Domain\Enum\IntentDecision;
use Semitexa\Os\Domain\Model\IntentOutcome;
use Semitexa\Os\Tests\Fixtures\HasAnOsChat;
use Semitexa\Os\Tests\Fixtures\PlayedModel;
use Semitexa\Platform\Settings\Domain\Contract\SettingsStoreInterface;
use Symfony\Component\Console\Application;

/**
 * The chat is all a person sees of a turn: the shell takes its cards away and shows the conversation. So what
 * is written there has to say what was done, or it is asked for a second time.
 *
 * The skills and the model are played: the real runner, executor and conversation are behind them.
 */
final class ChatSaysWhatRanTest extends TestCase
{
    use HasAnOsChat;

    private FakeHttpClient $model;

    /** Classes that exist, for skills that do not: the executor asks for the class, the test plays the skill. */
    private const PLAYED = [
        'first' => \stdClass::class,
        'second' => \ArrayObject::class,
        'third' => \SplObjectStorage::class,
        'sell' => \SplStack::class,
        'Desk' => \SplQueue::class,
    ];

    /** @var array<string, ToolResult> what a skill answers, by its name; one not named here says "<name> is done." */
    private array $answers = [];

    /** @var list<string> the skills that were run, in order */
    private array $ran = [];

    /** What the desktop kept of its open windows; null = none was ever opened. */
    private ?string $windows = null;

    #[Test]
    public function a_skill_that_failed_is_not_reported_as_run(): void
    {
        $this->answers = ['os:status' => ToolResult::error('The console is not there.')];

        $outcome = $this->runner()->approveAndExecute('how is the console?', 'os:status', [], SkillScope::unrestricted());

        self::assertSame([IntentDecision::Executed, 1, 'The console is not there.'], [$outcome->decision, $outcome->exitCode, $outcome->error]);
        self::assertSame(['assistant: (failed) The console is not there.'], $this->said());
    }

    #[Test]
    public function a_chain_that_stopped_says_what_ran_what_failed_and_what_did_not_run(): void
    {
        $this->answers = ['recall' => ToolResult::error('Nothing is known about Anna.')];

        $outcome = $this->runner()->executePipeline('look at Anna', [
            ['skill' => 'os:status', 'arguments' => []],
            ['skill' => 'recall', 'arguments' => ['query' => 'Anna']],
            ['skill' => 'set-user-name', 'arguments' => ['name' => 'Anna']],
            ['skill' => 'os:updates', 'arguments' => []],
        ], SkillScope::unrestricted());

        self::assertSame(['os:status', 'recall'], $this->ran);
        self::assertSame([1, 'Nothing is known about Anna.', ['os:status', 'recall']], [$outcome->exitCode, $outcome->error, array_column($outcome->pipeline, 'skill')]);
        self::assertSame(
            ["assistant: » os:status\nos:status is done.\n\n» recall\n(failed) Nothing is known about Anna.\n\nNot run: set-user-name, os:updates."],
            $this->said(),
        );
    }

    /** @return iterable<string, array{array{skill: string, arguments: array<string, mixed>}, list<string>, string}> */
    public static function refusedSteps(): iterable
    {
        // Known before anything runs, so nothing runs: a chain rejected half way has already done something.
        yield 'a skill this person does not have' => [
            ['skill' => 'sell-the-house', 'arguments' => []],
            [],
            "Unknown skill 'sell-the-house' in pipeline — rejected, no step was run.",
        ];
        // The executor's own refusals came out as a 500, after the steps before had run.
        yield 'an argument the skill does not take' => [
            ['skill' => 'recall', 'arguments' => ['query' => 'Anna', 'delete' => true]],
            ['os:status'],
            "» os:status\nos:status is done.\n\n» recall\n(failed) Argument 'delete' is not allowlisted for skill 'recall'.\n\nNot run: os:updates.",
        ];
    }

    /**
     * @param array{skill: string, arguments: array<string, mixed>} $refused
     * @param list<string> $ran
     */
    #[Test]
    #[DataProvider('refusedSteps')]
    public function a_step_that_may_not_run_is_answered_with_what_ran_before_it(array $refused, array $ran, string $said): void
    {
        $this->runner()->executePipeline('do it all', [
            ['skill' => 'os:status', 'arguments' => []],
            $refused,
            ['skill' => 'os:updates', 'arguments' => []],
        ], SkillScope::unrestricted());

        self::assertSame([$ran, ['assistant: ' . $said]], [$this->ran, $this->said()]);
    }

    /** @return iterable<string, array{string, string}> */
    public static function refusedApprovals(): iterable
    {
        yield 'a skill this person does not have' => ['sell-the-house', "Unknown skill 'sell-the-house' — rejected."];
        yield 'an argument the skill does not take' => ['os:status', "(failed) Skill 'os:status' does not accept arguments."];
    }

    #[Test]
    #[DataProvider('refusedApprovals')]
    public function an_approval_that_is_refused_is_answered_too(string $skill, string $said): void
    {
        $this->runner()->approveAndExecute('do it', $skill, ['loudly' => true], SkillScope::unrestricted());

        self::assertSame([[], ['assistant: ' . $said]], [$this->ran, $this->said()]);
    }

    /** The shell approves what stands in `pipeline`: with the skills that ran there, it ran those again and not the one approved. */
    #[Test]
    public function an_approval_after_two_skills_ran_is_for_the_skill_it_names(): void
    {
        $outcome = $this->turn(['call' => 'first'], ['call' => 'second'], ['call' => 'sell', 'with' => ['price' => '1']]);

        self::assertSame(
            [IntentDecision::NeedsConfirmation, 'sell', ['price' => '1'], []],
            [$outcome->decision, $outcome->skill, $outcome->arguments, $outcome->pipeline],
        );
        self::assertSame(['first', 'second'], $this->ran);
        self::assertSame("Already done: first, second.\n\nMay I do this: Sell?", $outcome->message);
        self::assertSame(['first', 'second'], array_column($outcome->done, 'skill'));
    }

    /** Of a model that takes no tools: it plans the whole at once. One that takes them is asked again after each step. */
    #[Test]
    public function a_chain_of_one_is_approved_with_its_arguments(): void
    {
        $sell = ['skill' => 'sell', 'arguments' => ['price' => '1']];
        $first = ['skill' => 'first', 'arguments' => []];

        $one = $this->planned([$sell]);
        self::assertSame(['sell', ['price' => '1'], [], 'May I do this: Sell?'], [$one->skill, $one->arguments, $one->pipeline, $one->message]);

        $two = $this->planned([$first, $sell]);
        self::assertSame([[], [$first, $sell], 'May I do this: First, Sell?'], [$two->arguments, $two->pipeline, $two->message]);
        self::assertSame([], $this->ran);
    }

    /** What follows a yes is kept as an answer of its own: without words here, the request would be told as one nobody answered. */
    #[Test]
    public function a_request_that_waits_for_a_yes_always_leaves_words(): void
    {
        $first = ['skill' => 'first', 'arguments' => []];
        $sell = ['skill' => 'sell', 'arguments' => ['price' => '1']];

        self::assertSame(
            ['May I do this: Sell?', 'May I do this: Sell?', 'May I do this: First, Sell?'],
            [$this->turn(['call' => 'sell', 'with' => ['price' => '1']])->displayText(), $this->planned([$sell])->displayText(), $this->planned([$first, $sell])->displayText()],
        );
    }

    /** @return iterable<string, array{array<string, mixed>, IntentDecision, string}> */
    public static function endings(): iterable
    {
        yield 'a question' => [['call' => 'ask_user', 'with' => ['message' => 'At what time?']], IntentDecision::Ask, "Already done: first. Failed: second.\n\nAt what time?"];
        yield 'a refusal' => [['call' => 'refuse_request', 'with' => ['message' => 'Not that.']], IntentDecision::Refuse, "Already done: first. Failed: second.\n\nNot that."];
        yield 'a window' => [['call' => 'Desk'], IntentDecision::OpenDialog, "Already done: first. Failed: second.\n\nOpened Desk in Focus."];
        yield 'a chain nobody can run' => [['chain' => [['skill' => 'nothing', 'arguments' => []]]], IntentDecision::Error, "Already done: first. Failed: second.\n\nPlanner proposed unknown skill 'nothing' — rejected."];
        // The planner words an answer from what the skills returned.
        yield 'an answer' => [['call' => 'final_answer', 'with' => ['message' => 'First is done, second is closed.']], IntentDecision::Answer, 'First is done, second is closed.'];
    }

    /** Gemini calls a skill as a tool; a model that cannot reads of the skills and answers in JSON. */
    #[Test]
    public function a_model_that_takes_no_tools_is_told_of_the_skills(): void
    {
        $this->turn(['call' => 'final_answer', 'with' => ['message' => 'Hello.']]);
        /** @var array{tools?: list<array{functionDeclarations: list<array{name: string}>}>} $sent */
        $sent = json_decode($this->model->recorded()[0]->body, true, 16, JSON_THROW_ON_ERROR);
        self::assertContains('sell', array_column($sent['tools'][0]['functionDeclarations'] ?? [], 'name'));

        $asked = [];
        self::assertSame('Hello.', $this->told('{"type":"answer","message":"Hello."}', $asked)->message);
        self::assertSame([[]], array_map(static fn (LlmRequest $request): array => $request->tools, $asked));
        self::assertStringContainsString('sell', $asked[0]->systemPrompt);
    }

    /** A proxy at a provider's address quotes a part of the key it was sent, and a person here may be a guest of the site. */
    #[Test]
    public function a_model_that_fails_half_way_is_worded_without_what_its_provider_wrote(): void
    {
        $outcome = $this->turn(['call' => 'first'], ['fails' => 401]);

        self::assertSame(
            [IntentDecision::Refuse, "first is done.\n\nThe AI provider does not accept the key it is given. The server’s owner can change it in AI providers.", 'The language model gave no answer.', null],
            [$outcome->decision, $outcome->message, $outcome->reason, $outcome->error],
        );
    }

    /** @param array<string, mixed> $end */
    #[Test]
    #[DataProvider('endings')]
    public function a_turn_that_ends_otherwise_says_what_it_did_before(array $end, IntentDecision $decision, string $said): void
    {
        $this->answers = ['second' => ToolResult::error('Closed.')];

        $outcome = $this->turn(['call' => 'first'], ['call' => 'second'], $end);

        self::assertSame([$decision, $said], [$outcome->decision, $outcome->displayText()]);
        // The shell does the second half of some skills, and learns here which of them went well.
        self::assertSame(['first'], array_column($outcome->done, 'skill'));
    }

    #[Test]
    public function a_planned_chain_says_what_each_skill_of_it_did(): void
    {
        $this->answers = ['second' => ToolResult::error('Closed.')];
        $chain = array_map(static fn (string $skill): array => ['skill' => $skill, 'arguments' => []], ['first', 'second', 'third']);

        $outcome = $this->planned($chain);

        self::assertSame([IntentDecision::Executed, "» first\nfirst is done.\n\n» second\n(failed) Closed.\n\nNot run: third."], [$outcome->decision, $outcome->displayText()]);
        self::assertSame(['first'], array_column($outcome->done, 'skill'));

        $long = $this->planned([...$chain, ...$chain]);
        self::assertSame([IntentDecision::Error, 'Planner proposed a pipeline with no steps, or with too many.'], [$long->decision, $long->displayText()]);

        $nobody = $this->planned([...$chain, ['skill' => 'nothing', 'arguments' => []]]);
        self::assertSame([IntentDecision::Error, "Pipeline references unknown skill 'nothing' — rejected."], [$nobody->decision, $nobody->displayText()]);
    }

    #[Test]
    public function a_window_that_is_open_already_is_asked_about_after_what_ran(): void
    {
        $this->windows = (string) json_encode(['dialogs' => [['id' => 'w1', 'skill' => 'Desk', 'title' => 'Desk', 'icon' => null, 'entry' => '/os/app/desk', 'state' => 'normal']]]);

        $outcome = $this->turn(['call' => 'first'], ['call' => 'Desk']);

        self::assertSame(
            [IntentDecision::DialogExists, "Already done: first.\n\nDesk is already open. Open another, or switch to the one in Focus?", ['first']],
            [$outcome->decision, $outcome->message, array_column($outcome->done, 'skill')],
        );
    }

    #[Test]
    public function a_model_that_cannot_be_reached_is_said_in_the_chat(): void
    {
        $this->runner(reachable: false)->run('hello', SkillScope::unrestricted());

        $chat = $this->said();
        // Both were written within one millisecond here, and the ids of one millisecond are in no order.
        sort($chat);
        self::assertSame(
            ['assistant: I cannot reach my language model right now. Please try again in a minute.', 'user: hello'],
            $chat,
        );
    }

    /**
     * A page whose request brought no answer looks for it in the conversation, by the mark it gave the message. The
     * model is told an answer together with the words it answers, and the answer keeps those itself.
     */
    #[Test]
    public function a_message_and_what_came_of_it_carry_the_mark_its_page_gave_it(): void
    {
        $runner = $this->runner(reachable: false);
        $asks = new IntentPayload();
        $asks->setIntent('hello');
        $asks->setRef('m-1');
        $yes = new ApproveSkillPayload();
        $yes->setIntent('how are you?');
        $yes->setSkill('os:status');
        $yes->setRef('m-2');
        $chain = new ApprovePipelinePayload();
        $chain->setIntent('how are you and what is new?');
        $chain->setSteps([['skill' => 'os:status']]);
        $chain->setRef('m-3');

        $by = ['runner' => $runner, 'scopes' => new OsSkillScope()];
        $this->createWithDependencies(IntentHandler::class, $by)->handle($asks, new ResourceResponse());
        $this->createWithDependencies(ApproveSkillHandler::class, $by)->handle($yes, new ResourceResponse());
        $this->createWithDependencies(PipelineHandler::class, $by)->handle($chain, new ResourceResponse());

        $marks = array_map(
            static fn (array $turn): array => [$turn['role'], $turn['meta']['decision'] ?? null, $turn['meta']['ref'], $turn['meta']['asked'] ?? null],
            $this->conversation->turns(),
        );
        sort($marks); // the ids of one millisecond are in no order
        self::assertSame([
            ['assistant', 'error', 'm-1', 'hello'],
            ['assistant', 'executed', 'm-2', 'how are you?'],
            ['assistant', 'executed', 'm-3', 'how are you and what is new?'],
            ['user', null, 'm-1', null],
        ], $marks);
    }

    #[Test]
    #[TestWith(['lz4x-0k9', 'lz4x-0k9'])]
    #[TestWith(["lz4x\n", ''])]
    #[TestWith(['<b>', ''])]
    #[TestWith([''])]
    public function a_mark_of_another_shape_marks_nothing(string $given, string $kept = ''): void
    {
        $payload = new IntentPayload();
        $payload->setRef($given);
        self::assertSame($kept, $payload->getRef());

        $payload->setRef(str_repeat('a', 65));
        self::assertSame('', $payload->getRef());
    }

    /**
     * One turn over a manifest of its own, the planner playing $plays in order: a tool call, a chain in the text
     * form a planner without tools answers in, or a failure with this HTTP status.
     *
     * @param array{call?: string, with?: array<string, mixed>, chain?: list<array{skill: string, arguments: array<string, mixed>}>, fails?: int} ...$plays
     */
    private function turn(array ...$plays): IntentOutcome
    {
        $runner = $this->runner();
        foreach ($plays as $play) {
            $part = isset($play['chain'])
                ? ['text' => json_encode(['type' => 'propose_pipeline', 'steps' => $play['chain']])]
                : ['functionCall' => ['name' => $play['call'] ?? '', 'args' => $play['with'] ?? []]];
            $this->model->queue(isset($play['fails'])
                ? HttpResponse::make($play['fails'], '{"error":{"message":"The key sk-…wxyz is not known"}}')
                : HttpResponse::make(200, (string) json_encode(['candidates' => [['content' => ['parts' => [$part]]]]])));
        }

        return self::orchestrated($runner);
    }

    /** @param list<array{skill: string, arguments: array<string, mixed>}> $chain */
    private function planned(array $chain): IntentOutcome
    {
        return $this->told((string) json_encode(['type' => 'propose_pipeline', 'steps' => $chain]));
    }

    /**
     * A turn with a model that takes no tools, and says $json.
     *
     * @param list<LlmRequest> $asked
     */
    private function told(string $json, array &$asked = []): IntentOutcome
    {
        $runner = $this->runner();
        (new \ReflectionProperty($runner, 'providers'))->setValue($runner, (new LlmProviderResolver())->withProvider(new PlayedModel(
            static function (LlmRequest $request) use (&$asked, $json): LlmResponse {
                $asked[] = $request;

                return new LlmResponse($json, true);
            },
        )));

        return self::orchestrated($runner);
    }

    private static function orchestrated(SkillLoopRunner $runner): IntentOutcome
    {
        $skills = array_map(self::skill(...), array_keys(self::PLAYED));
        $manifest = new ScopedSkillManifest(new SkillManifest('test', '', $skills), SkillLoopRunner::OS_CHANNELS);
        $outcome = (new \ReflectionMethod($runner, 'orchestrate'))->invoke($runner, 'do it', $manifest, '');
        self::assertInstanceOf(IntentOutcome::class, $outcome);

        return $outcome;
    }

    private static function skill(string $name): SkillEntry
    {
        return new SkillEntry(
            name: $name,
            sourceCommand: null,
            summary: $name,
            useWhen: '',
            avoidWhen: '',
            riskLevel: AiRiskLevel::Low,
            confirmation: $name === 'sell' ? AiConfirmationMode::Always : AiConfirmationMode::Never,
            supportsDryRun: false,
            argumentPolicy: AiArgumentPolicy::All,
            inputs: [],
            channels: [$name === 'Desk' ? 'ui' : 'web'],
            executionKind: AiExecutionKind::DirectCommand,
            skillClass: self::PLAYED[$name],
            entry: $name === 'Desk' ? '/os/app/desk' : null,
            hints: ['readOnly' => $name !== 'sell', 'destructive' => false, 'idempotent' => false, 'openWorld' => false],
        );
    }

    private function runner(bool $reachable = true): SkillLoopRunner
    {
        $this->model = (new FakeHttpClient())->when('GET', '#/models/#', HttpResponse::make($reachable ? 200 : 503, '{"name":"played"}'));
        $gemini = $this->createWithDependencies(GeminiProvider::class, [
            'apiKey' => 'k', 'baseUrl' => 'https://gemini.test', 'model' => 'played', 'timeout' => 5, 'maxRetries' => 0,
            'connectTimeout' => 1, 'contextCache' => false, 'contextCacheTtl' => 1, 'contextCacheMinChars' => 1, 'http' => $this->model,
        ]);
        $settings = $this->createStub(SettingsStoreInterface::class);
        $desktop = $this->createStub(SettingsStoreInterface::class);
        $desktop->method('get')->willReturn($this->windows);
        $runner = $this->createWithDependencies(SkillLoopRunner::class, [
            ...$this->osChat($gemini),
            'scopes' => new TenantSkillScope(),
            'dialogs' => $this->createWithDependencies(OpenDialogStore::class, ['settings' => $desktop]),
            'prefs' => $this->createWithDependencies(OsPreferences::class, ['settings' => $settings]),
            // The OS persona reads the site's own settings and graph; what the model is told is not the question here.
            'personas' => new PersonaRegistry($this->createStub(ClassDiscovery::class)),
        ]);
        $names = array_flip(self::PLAYED);
        foreach ((new TenantSkillScope())->manifestFor(SkillScope::unrestricted(), SkillLoopRunner::OS_CHANNELS)->skills() as $skill) {
            $names[(string) $skill->skillClass] = $skill->name;
        }
        $played = fn (string $name): ToolResult => $this->play($name);
        (new \ReflectionProperty($runner, 'executor'))->setValue($runner, new SkillExecutor(
            new Application(),
            static fn (string $class): ToolInterface => new class ($names[$class] ?? $class, $played) implements ToolInterface {
                /** @param \Closure(string): ToolResult $played */
                public function __construct(private readonly string $name, private readonly \Closure $played)
                {
                }

                public function call(array $arguments, ToolCall $call): ToolResult
                {
                    return ($this->played)($this->name);
                }
            },
        ));

        return $runner;
    }

    private function play(string $name): ToolResult
    {
        $this->ran[] = $name;

        return $this->answers[$name] ?? ToolResult::text($name . ' is done.');
    }
}
