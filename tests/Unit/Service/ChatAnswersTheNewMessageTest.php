<?php

declare(strict_types=1);

namespace Semitexa\Os\Tests\Unit\Service;

require_once __DIR__ . '/../../Fixtures/HasAnOsChat.php';
require_once __DIR__ . '/../../Fixtures/PlayedModel.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Assistant\Application\Service\PersonaRegistry;
use Semitexa\Assistant\Application\Service\SkillExecutor;
use Semitexa\Assistant\Application\Service\TenantSkillScope;
use Semitexa\Assistant\Domain\Model\SkillScope;
use Semitexa\Core\Discovery\ClassDiscovery;
use Semitexa\Core\Tool\ToolCall;
use Semitexa\Core\Tool\ToolInterface;
use Semitexa\Core\Tool\ToolResult;
use Semitexa\Llm\Domain\Model\LlmRequest;
use Semitexa\Llm\Domain\Model\LlmResponse;
use Semitexa\Os\Application\Service\OpenDialogStore;
use Semitexa\Os\Application\Service\OsPreferences;
use Semitexa\Os\Application\Service\SkillLoopRunner;
use Semitexa\Os\Domain\Enum\IntentDecision;
use Semitexa\Os\Domain\Model\IntentOutcome;
use Semitexa\Os\Tests\Fixtures\HasAnOsChat;
use Semitexa\Os\Tests\Fixtures\PlayedModel;
use Semitexa\Platform\Settings\Domain\Contract\SettingsStoreInterface;
use Symfony\Component\Console\Application;

/**
 * Each message gets its own answer; what was asked for before it is not done again.
 *
 * After "switch to Ukrainian" the chat told every question that the language is switched: the model was shown the
 * oldest turns that waited for a summary, not the newest, and the request stood beside each question as if it had
 * no answer (tk-os-chat-repeats-the-change-of-language). The model is played as the production one was measured:
 * a request without an answer beside the new message is done, one that has its answer is left alone.
 */
final class ChatAnswersTheNewMessageTest extends TestCase
{
    use HasAnOsChat;

    private const QUESTIONS = ['яка твоя роль на цьому проєкті', 'скільки буде сім разів вісім?', 'яка столиця Франції?'];

    /** @var array<string, array<string, mixed>> what is asked for, and what the model proposes for it */
    private const REQUESTS = [
        'Перейди на українську мову' => ['type' => 'propose_skill', 'skill' => 'set-locale', 'arguments' => ['locale' => 'uk']],
        'switch to dark theme' => ['type' => 'propose_skill', 'skill' => 'set-theme-mode', 'arguments' => ['mode' => 'dark']],
        'мене звати Тарас' => ['type' => 'propose_skill', 'skill' => 'set-user-name', 'arguments' => ['name' => 'Тарас']],
        'remember that I work with Anna' => ['type' => 'propose_skill', 'skill' => 'remember', 'arguments' => ['what' => 'Anna']],
        'find Anna in my world' => ['type' => 'propose_skill', 'skill' => 'show-in-world', 'arguments' => ['query' => 'Anna']],
        'open the calendar' => ['type' => 'propose_skill', 'skill' => 'Calendar', 'arguments' => []],
        'sell the house' => ['type' => 'propose_skill', 'skill' => 'sell-the-house', 'arguments' => []],
        'how are you and what is new?' => ['type' => 'propose_pipeline', 'steps' => [['skill' => 'os:status', 'arguments' => []], ['skill' => 'os:updates', 'arguments' => []]]],
        'who is Oleh?' => ['type' => 'propose_skill', 'skill' => 'recall', 'arguments' => ['query' => 'Oleh']],
    ];

    /** @var list<string> the skills that were run, in order */
    private array $ran = [];

    private PlayedModel $model;

    private int $marks = 0;

    /** How often the model was asked, summaries apart. */
    private int $asked = 0;

    /** @var (\Closure(): void)|null what happens while the model answers the next request, once */
    private ?\Closure $meanwhile = null;

    /** @var array<string, object> what stays of a conversation when its page is loaded again */
    private array $chat = [];

    /** @return iterable<string, array{string, IntentDecision, list<string>}> what is asked for, how it ends, what it runs */
    public static function requests(): iterable
    {
        yield 'the language, after which the page loads itself again' => ['Перейди на українську мову', IntentDecision::Executed, ['set-locale']];
        yield 'the theme' => ['switch to dark theme', IntentDecision::Executed, ['set-theme-mode']];
        yield 'the name of the person' => ['мене звати Тарас', IntentDecision::Executed, ['set-user-name']];
        yield 'a thing to remember' => ['remember that I work with Anna', IntentDecision::Executed, ['remember']];
        yield 'a view the page opens itself' => ['find Anna in my world', IntentDecision::Executed, ['show-in-world']];
        yield 'a window' => ['open the calendar', IntentDecision::OpenDialog, []];
        yield 'a chain' => ['how are you and what is new?', IntentDecision::Executed, ['os:status', 'os:updates']];
        yield 'one that failed' => ['who is Oleh?', IntentDecision::Executed, ['recall']];
    }

    /** @param list<string> $runs */
    #[Test]
    #[DataProvider('requests')]
    public function three_questions_after_a_request_get_three_answers(string $request, IntentDecision $end, array $runs): void
    {
        $this->talkThatCannotBeSummarised();

        self::assertSame($end, $this->say($request)->decision);

        self::assertSame(self::answers(self::QUESTIONS), $this->ask(self::QUESTIONS));
        self::assertSame($runs, $this->ran, 'nothing of it is done a second time');
    }

    #[Test]
    public function a_request_that_waits_for_a_yes_is_not_proposed_again(): void
    {
        $this->talkThatCannotBeSummarised();
        // No skill of the framework asks first: what the chat keeps of such a request is written here by hand.
        $this->saidBefore(['sell the house', 'It sells the house.']);

        self::assertSame(self::answers(self::QUESTIONS), $this->ask(self::QUESTIONS));
    }

    #[Test]
    public function a_long_conversation_that_waits_for_its_summary_does_not_answer_for_the_new_message(): void
    {
        $old = [];
        foreach (range(1, 6) as $ignored) {
            foreach (array_keys(self::REQUESTS) as $request) {
                array_push($old, $request, 'Done.');
            }
        }
        // One message long ago got no answer: a window counted by turns ends at a request from there on, not at its answer.
        $this->talk(['open the calendar']);
        $this->saidBefore($old);

        self::assertSame(self::answers(self::QUESTIONS), $this->ask(self::QUESTIONS));
        self::assertSame([], $this->ran);
        self::assertCount(3, $this->model->summaries, 'the old turns are folded meanwhile, a part with each message');
    }

    #[Test]
    public function a_message_whose_request_broke_is_not_done_with_the_next_one(): void
    {
        $this->talk(self::smallTalk(2));
        $this->meanwhile = static fn () => throw new \RuntimeException('Too many connections');
        try {
            $this->say('Перейди на українську мову');
            $broke = '';
        } catch (\RuntimeException $e) {
            $broke = $e->getMessage();
        }
        self::assertSame(['Too many connections', 'user: Перейди на українську мову'], [$broke, array_slice($this->said(), -1)[0]]);

        self::assertSame(self::answers(self::QUESTIONS), $this->ask(self::QUESTIONS));
        self::assertSame([], $this->ran);

        // Asked for again it is done.
        $this->say('Перейди на українську мову');
        self::assertSame(['set-locale'], $this->ran);
    }

    /**
     * As the production model did it: it took the "switched" of the message before for a promise of its own that
     * nothing confirmed, and proposed the switch again with every message until it saw a result beside it.
     */
    #[Test]
    #[DataProvider('repeated')]
    public function a_model_that_does_an_earlier_request_again_answers_the_message_all_the_same(string $request, string $skill, string $told): void
    {
        $this->talk([$request, $told, 'thank you', 'You are welcome.'], insists: self::REQUESTS[$request]);

        self::assertSame(self::answers(self::QUESTIONS), $this->ask(self::QUESTIONS));
        self::assertSame([$skill, $skill, $skill], $this->ran, 'once with each message');
    }

    /** @return iterable<string, array{string, string, string}> what was asked for, the skill for it, and what the chat said then */
    public static function repeated(): iterable
    {
        yield 'the language' => ['Перейди на українську мову', 'set-locale', 'Done.'];
        yield 'a thing to remember' => ['remember that I work with Anna', 'remember', 'Done.'];
        yield 'a skill that says nothing' => ['find Anna in my world', 'show-in-world', 'Ran show-in-world.'];
    }

    /** The shell opens the Workspace for this one: it learns from the outcome that it is to, and from the chat when the outcome was lost on the way. */
    #[Test]
    public function what_ran_beside_an_answer_is_left_to_the_shell(): void
    {
        $this->talk(['find Anna in my world', 'Ran show-in-world.'], insists: self::REQUESTS['find Anna in my world']);

        $outcome = $this->say('find Anna in my world once more');

        self::assertSame(['answer', [['skill' => 'show-in-world', 'arguments' => ['query' => 'Anna']]]], [$outcome->toArray()['decision'], $outcome->toArray()['done']]);
        $kept = array_slice($this->conversation->turns(), -1)[0]['meta'] ?? [];
        self::assertSame(['answer', null, $outcome->done], [$kept['decision'] ?? '', $kept['skill'] ?? null, $kept['done'] ?? null]);
    }

    /** The words of both together may have been said before as well. */
    #[Test]
    public function one_step_more_is_one(): void
    {
        $proposals = [self::REQUESTS['remember that I work with Anna'], ['type' => 'propose_skill', 'skill' => 'os:status', 'arguments' => []]];
        $asked = 0;
        $this->chat = $this->osChat(new PlayedModel(static function () use ($proposals, &$asked): LlmResponse {
            return new LlmResponse((string) json_encode($proposals[$asked++] ?? ['type' => 'answer', 'message' => 'A third question.']), true);
        }));
        $this->saidBefore(['remember that I work with Anna', 'Done.', 'and how are you?', "» remember\nDone.\n\n» os:status\nDone."]);

        self::assertSame("» remember\nDone.\n\n» os:status\nDone.", $this->say('both again')->displayText());
        self::assertSame([2, ['remember', 'os:status']], [$asked, $this->ran]);
    }

    /** One step more is for words that were said already. A request that is new ends with the words of its skill, as before. */
    #[Test]
    public function a_new_request_costs_one_question_to_the_model(): void
    {
        $this->talk(self::smallTalk(1), insists: self::REQUESTS['switch to dark theme']);
        self::assertSame('Done.', $this->say('switch to dark theme')->displayText());

        self::assertSame(['Done.', 1, ['set-theme-mode']], [$this->conversation->newestAfter('', 1)[0]['text'], $this->asked, $this->ran]);
    }

    /** The person pressed Clear while the model was still at it. Its answer comes all the same. */
    #[Test]
    public function an_answer_brings_no_words_back_into_a_chat_that_was_cleared_meanwhile(): void
    {
        $this->talk(self::smallTalk(1));
        $this->meanwhile = function (): void {
            $this->conversation->clear();
        };

        self::assertSame(self::answers(self::QUESTIONS), $this->ask(self::QUESTIONS));

        self::assertSame(
            ['', self::QUESTIONS[1], self::QUESTIONS[1], self::QUESTIONS[2], self::QUESTIONS[2]],
            array_column($this->conversation->newestAfter('', 10), 'asked'),
        );
    }

    /** @return list<string> */
    private static function smallTalk(int $times): array
    {
        return array_merge(...array_map(static fn (int $i): array => ['how are you, for the ' . $i . '. time?', 'Well, thank you.'], range(1, $times)));
    }

    /**
     * @param list<string> $questions
     * @return list<string>
     */
    private static function answers(array $questions): array
    {
        return array_map(static fn (string $question): string => 'About: ' . $question, $questions);
    }

    /**
     * What was said before waits for a summary the model cannot write, and one turn of it nobody asked for: the
     * 18th turn that waits, the last one the model was shown, is the request that comes next.
     */
    private function talkThatCannotBeSummarised(): void
    {
        $this->talk([...self::smallTalk(8), 'I noticed the coastal house and wove it into your world.'], folds: false);
    }

    /**
     * @param list<string> $before what was said, the person first
     * @param array<string, mixed> $insists what the model proposes with every message until it sees a result beside it; [] = nothing
     */
    private function talk(array $before, bool $folds = true, array $insists = []): void
    {
        $this->model = new PlayedModel(function (LlmRequest $request) use ($folds, $insists): LlmResponse {
            [$meanwhile, $this->meanwhile] = [$this->meanwhile, null];
            $meanwhile?->__invoke();
            if (str_contains($request->userMessage, "NEW TURNS:\n")) {
                return $folds ? new LlmResponse('{"summary":"They talked.","active_intent":""}', true) : new LlmResponse('', false, 'overloaded');
            }
            $this->asked++;
            if ($insists !== []) {
                [$question, $results] = explode("\n\nResults so far:\n", $request->userMessage, 2) + [1 => ''];
                $says = $results !== '' ? ['type' => 'answer', 'message' => 'About: ' . $question] : $insists + ['reason' => 'Nothing confirmed it.'];

                return new LlmResponse((string) json_encode($says), true);
            }
            // A provider hands the model what one side says in a row as one message.
            $beside = [$request->userMessage];
            for ($i = count($request->history) - 1; $i >= 0 && $request->history[$i]['role'] === 'user'; $i--) {
                array_unshift($beside, $request->history[$i]['content']);
            }
            foreach ($beside as $asked) {
                if (isset(self::REQUESTS[$asked])) {
                    return new LlmResponse((string) json_encode(self::REQUESTS[$asked] + ['reason' => 'It was asked for.']), true);
                }
            }

            $told = in_array(['role' => 'user', 'content' => $request->userMessage], $request->history, true) ? 'Told of it twice: ' : 'About: ';

            return new LlmResponse((string) json_encode(['type' => 'answer', 'message' => $told . $request->userMessage]), true);
        });
        $this->chat = $this->osChat($this->model);
        $this->saidBefore($before);
    }

    /**
     * @param list<string> $questions
     * @return list<string> what the chat says to each, on a page that was just loaded
     */
    private function ask(array $questions): array
    {
        $page = $this->loadedPage();

        return array_map(fn (string $question): string => $this->say($question, $page)->displayText(), $questions);
    }

    /** One message of a page, under a mark of its own as the shell sends it. */
    private function say(string $words, ?SkillLoopRunner $page = null): IntentOutcome
    {
        $page ??= $this->loadedPage();
        usleep(1100);

        return $page->run($words, SkillScope::unrestricted(), 'message-' . ++$this->marks);
    }

    /** A page loaded anew has nothing but what was stored. */
    private function loadedPage(): SkillLoopRunner
    {
        $settings = $this->createStub(SettingsStoreInterface::class);
        $scopes = new TenantSkillScope();
        $runner = $this->createWithDependencies(SkillLoopRunner::class, [
            ...$this->chat,
            'scopes' => $scopes,
            'dialogs' => $this->createWithDependencies(OpenDialogStore::class, ['settings' => $settings]),
            'prefs' => $this->createWithDependencies(OsPreferences::class, ['settings' => $settings]),
            // The OS persona reads the site's own settings and graph; what the model is told of them is not the question here.
            'personas' => new PersonaRegistry($this->createStub(ClassDiscovery::class)),
        ]);
        $names = [];
        foreach ($scopes->manifestFor(SkillScope::unrestricted(), SkillLoopRunner::OS_CHANNELS)->skills() as $skill) {
            $names[(string) $skill->skillClass] = $skill->name;
        }
        $played = function (string $class) use ($names): ToolResult {
            $this->ran[] = $names[$class] ?? $class;

            return match ($names[$class] ?? '') {
                'recall' => ToolResult::error('Nothing is known about Oleh.'),
                'show-in-world' => ToolResult::text(''),
                default => ToolResult::text('Done.'),
            };
        };
        (new \ReflectionProperty($runner, 'executor'))->setValue($runner, new SkillExecutor(
            new Application(),
            static fn (string $class): ToolInterface => new class ($class, $played) implements ToolInterface {
                /** @param \Closure(string): ToolResult $played */
                public function __construct(private readonly string $class, private readonly \Closure $played)
                {
                }

                public function call(array $arguments, ToolCall $call): ToolResult
                {
                    return ($this->played)($this->class);
                }
            },
        ));

        return $runner;
    }
}
