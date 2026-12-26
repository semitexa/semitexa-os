<?php

declare(strict_types=1);

namespace Semitexa\Os\Tests\Unit\Service;

require_once __DIR__ . '/../../Fixtures/HasAnOsChat.php';
require_once __DIR__ . '/../../Fixtures/PlayedModel.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Semitexa\Llm\Domain\Model\LlmRequest;
use Semitexa\Llm\Domain\Model\LlmResponse;
use Semitexa\Os\Application\Service\ConversationMemory;
use Semitexa\Os\Application\Service\ConversationStore;
use Semitexa\Os\Tests\Fixtures\HasAnOsChat;
use Semitexa\Os\Tests\Fixtures\PlayedModel;

/**
 * The rolling summary — the mechanism that keeps a long conversation cheap to
 * replay without the assistant forgetting how it started.
 *
 * It was audited as unproven rather than broken: os_conversation_summary had no
 * rows on any install we could look at, so nothing showed the fold had ever
 * executed. It has since been driven end to end against a real model, which
 * folded six turns into an accurate Ukrainian summary. This keeps that proven
 * without needing a model.
 */
final class ConversationSummaryFoldTest extends TestCase
{
    use HasAnOsChat;

    /** LIVE_WINDOW (8) + FOLD_BATCH (6): the tail must exceed both to fold once. */
    private const TURNS = 16;

    private const NONE = 'assistant: [No answer was given to this message.]';

    private PlayedModel $model;

    private ?string $errorLogBefore = null;

    protected function tearDown(): void
    {
        if ($this->errorLogBefore !== null) {
            ini_set('error_log', $this->errorLogBefore);
        }
    }

    #[Test]
    public function a_conversation_past_the_window_folds_its_oldest_turns_into_a_summary(): void
    {
        $history = $this->memory()->before('', $this->model);

        self::assertLessThan(
            self::TURNS,
            count($history),
            'the fold never ran — every turn is still being replayed verbatim',
        );
        self::assertStringContainsString('folded summary', $history[0]['content']);

        // Kept for the next turn: on SQLite the write was refused and logged, and every turn folded the same six again.
        $kept = $this->summaries->get();
        self::assertSame(['a folded summary of the earlier turns', 'catching up'], [$kept['summary'], $kept['active_intent']]);
        self::assertNotSame('', $kept['covered_through_id']);
        $this->summaries->save('another', '', $kept['covered_through_id']);
        self::assertSame('another', $this->summaries->get()['summary'], 'the one row is replaced');
    }

    /**
     * The summary rides as a single leading context message rather than being
     * spliced into the system prompt, so the large static prefix stays
     * byte-identical and cacheable.
     */
    #[Test]
    public function the_summary_leads_the_history_as_one_context_message(): void
    {
        $history = $this->memory()->before('', $this->model);

        self::assertSame(
            ['role' => 'user', 'content' => "[Summary of the earlier conversation]\na folded summary of the earlier turns\n\n[The user's current focus]\ncatching up"],
            $history[0],
        );
        self::assertSame('turn number 9', $history[1]['content'], 'the verbatim window follows the summary');
    }

    /**
     * A provider outage must not silently drop turns: the cursor stays put so
     * the batch is retried rather than vanishing from the model's context.
     */
    #[Test]
    public function a_failed_summarization_leaves_the_turns_uncovered(): void
    {
        $memory = $this->memory(folds: false);
        $log = (string) tempnam(sys_get_temp_dir(), 'fold');
        $this->errorLogBefore = (string) ini_set('error_log', $log);

        $history = $memory->before('', $this->model);

        self::assertSame('', $this->summaries->get()['covered_through_id'], 'nothing may be recorded as covered');
        self::assertCount(self::TURNS, $history, 'every turn stays verbatim rather than being lost');
        self::assertStringContainsString('Conversation could not be summarised turns=8 waiting=16 provider=played model=played', (string) file_get_contents($log), 'and somebody can see it');
        unlink($log);
    }

    /** One summary for several turns, and none while there are few: a model is asked for each. */
    #[Test]
    #[TestWith([7, 0])]
    #[TestWith([13, 0])]
    #[TestWith([14, 1])]
    public function folding_starts_when_six_turns_wait_beyond_the_eight_newest(int $turns, int $summaries): void
    {
        $history = $this->memory(turns: $turns)->before('', $this->model);

        self::assertSame([$summaries, 'turn number ' . $turns], [count($this->model->summaries), $history[count($history) - 1 - $turns % 2]['content']]);
    }

    /** The window ended at the 18th turn after the summary, however many came later: the model answered that one. */
    #[Test]
    public function the_newest_turns_are_told_though_none_could_be_summarised(): void
    {
        $history = $this->memory(turns: 41, folds: false)->before('', $this->model);

        self::assertSame(['turn number 24', 'turn number 41'], [$history[0]['content'], $history[count($history) - 2]['content']]);
    }

    #[Test]
    public function a_long_backlog_costs_one_summary_a_message_and_hides_nothing_new(): void
    {
        $memory = $this->memory(turns: 60);

        $first = $memory->before('', $this->model);
        self::assertSame([1, 'turn number 60'], [count($this->model->summaries), $first[count($first) - 1]['content']]);
        self::assertStringEndsWith("Assistant: turn number 12", $this->model->summaries[0]->userMessage);

        $memory->before('', $this->model);
        self::assertStringContainsString("NEW TURNS:\nUser: turn number 13\n", $this->model->summaries[1]->userMessage);
        self::assertStringContainsString('a folded summary of the earlier turns', $this->model->summaries[1]->userMessage, 'what was folded before goes on in it');
        self::assertStringContainsString('catching up', $this->model->summaries[1]->userMessage);

        // 24 are folded by now, then 36, then 48; the 12 that are left are too few to fold.
        $memory->before('', $this->model);
        $memory->before('', $this->model);
        $last = $memory->before('', $this->model);
        self::assertSame([4, 'turn number 49'], [count($this->model->summaries), $last[1]['content']]);
    }

    /** Another tab, or the weaver, may write while a message waits for its answer. */
    #[Test]
    public function only_what_was_said_before_the_message_is_told_and_folded(): void
    {
        $memory = $this->memory(turns: 13);
        $message = $this->conversation->append(ConversationStore::ROLE_USER, 'the message');
        usleep(1100);
        $this->saidBefore(['said meanwhile', 'answered meanwhile']);

        $history = $memory->before($message, $this->model);

        self::assertSame([[], 14, 'turn number 13'], [$this->model->summaries, count($history), $history[12]['content']]);
    }

    /**
     * Two messages of one side in a row reach a provider as one, and the model does what the first asks for. A mark
     * tells an answer wherever it stands: two pages ask at once, and the weaver speaks where an answer is missing.
     *
     * @param list<string> $said "<role>: <text>", or "<role> <mark>: <text>"
     * @param list<string> $told
     */
    #[Test]
    #[DataProvider('messagesAndAnswers')]
    public function a_message_that_got_no_answer_is_told_as_such(array $said, array $told): void
    {
        $memory = $this->memory(turns: 0);
        $this->append($said);

        self::assertSame($told, array_map(static fn (array $turn): string => $turn['role'] . ': ' . $turn['content'], $memory->before('', $this->model)));
    }

    /** @return iterable<string, array{list<string>, list<string>}> */
    public static function messagesAndAnswers(): iterable
    {
        yield 'without marks the answer is the next turn' => [
            ['user: one', 'user: two', 'assistant: of two', 'assistant: by itself', 'user: three'],
            ['user: one', self::NONE, 'user: two', 'assistant: of two', 'assistant: by itself', 'user: three', self::NONE],
        ];
        yield 'two pages that ask at once' => [
            ['user a: one', 'user b: two', 'assistant a: of one', 'assistant b: of two'],
            ['user: one', 'user: two', 'assistant: of one', 'assistant: of two'],
        ];
        yield 'words of the assistant that answer nothing' => [
            ['user a: broke', 'assistant: by itself', 'user b: two', 'assistant c: of a yes'],
            ['user: broke', self::NONE, 'assistant: by itself', 'user: two', self::NONE, 'assistant: of a yes'],
        ];
        yield 'sent again after its answer, and broke' => [
            ['user a: one', 'assistant a: of one', 'user a: one', 'user b: two', 'assistant b: of two'],
            ['user: one', 'assistant: of one', 'user: one', self::NONE, 'user: two', 'assistant: of two'],
        ];
    }

    /** The two ids share their first part, the time, and the rest of an id is random: the answer's may be the greater one. */
    #[Test]
    public function an_answer_of_the_same_millisecond_as_the_message_is_told(): void
    {
        $memory = $this->memory(turns: 0);
        $this->append(['user a: one']);
        $answer = $this->conversation->append(ConversationStore::ROLE_ASSISTANT, 'of one', ['ref' => 'a']);
        $message = $this->conversation->append(ConversationStore::ROLE_USER, 'two', ['ref' => 'b']);
        $this->chatOrm->getQueryAdapter()->execute(
            'UPDATE os_conversation_turn SET id = :same WHERE id = :id',
            ['same' => substr($message, 0, 13) . '-7fff-bfff-ffffffffffff', 'id' => $answer],
        );

        self::assertSame(['one', 'of one'], array_column($memory->before($message, $this->model), 'content'));
    }

    /**
     * What is folded is told with the answers, wherever they stand. A message alone would stay in the summary as the
     * person's present wish, though it was done long ago. The eight newest turns are told word for word all the same.
     *
     * @param list<string> $said
     * @param int $old how many of them are folded, after six other turns
     */
    #[Test]
    #[TestWith([['user: Speak Ukrainian', 'assistant: Done.'], 1, "User: Speak Ukrainian\nAssistant: Done."])]
    #[TestWith([['user a: Speak Ukrainian', 'assistant: by itself', 'assistant a: Done.'], 1, "User: Speak Ukrainian\nAssistant: Done."])]
    #[TestWith([['user a: Speak Ukrainian', 'assistant: by itself', 'assistant a: Done.'], 2, "User: Speak Ukrainian\nAssistant: Done.\nAssistant: by itself"])]
    #[TestWith([['user a: Speak Ukrainian', 'assistant: by itself', 'assistant a: Done.'], 3, "User: Speak Ukrainian\nAssistant: by itself\nAssistant: Done."])]
    #[TestWith([['user a: Speak Ukrainian', 'user b: Make it dark', 'assistant a: Done.', 'assistant b: Dark.'], 2, "User: Speak Ukrainian\nAssistant: Done.\nUser: Make it dark\nAssistant: Dark."])]
    #[TestWith([['user a: Speak Ukrainian', 'user b: Make it dark', 'assistant b: Dark.', 'assistant a: Done.'], 3, "User: Speak Ukrainian\nAssistant: Done.\nUser: Make it dark\nAssistant: Dark."])]
    #[TestWith([['user a: Speak Ukrainian', 'user a: Speak Ukrainian', 'assistant a: Done.'], 2, "User: Speak Ukrainian\nAssistant: Done.\nUser: Speak Ukrainian\nAssistant: Done."])]
    #[TestWith([['user a: Speak Ukrainian', 'assistant a: Done.', 'user a: Speak Ukrainian', 'assistant a: Done already.'], 2, "User: Speak Ukrainian\nAssistant: Done."])]
    public function a_message_is_folded_with_its_answer_wherever_that_stands(array $said, int $old, string $told): void
    {
        $memory = $this->memory(turns: 6);
        $this->append($said);
        $this->append(array_map(static fn (int $i): string => 'assistant: later ' . $i, range(1, 8 - count($said) + $old)));

        $history = $memory->before('', $this->model);

        self::assertStringEndsWith("Assistant: turn number 6\n" . $told, $this->model->summaries[0]->userMessage);
        self::assertSame(
            [...array_map(static fn (string $turn): string => explode(': ', $turn)[1], array_slice($said, $old)), 'later 1'],
            array_column(array_slice($history, 1, count($said) - $old + 1), 'content'),
        );
        self::assertCount(1 + 8, $history, 'the summary and the eight newest');
    }

    /** It may be in work on another page: "nobody answered" would be untrue, and a wish that was met would be left in the summary. */
    #[Test]
    public function a_message_without_an_answer_is_left_out_of_the_summary_and_the_answer_is_told_once_it_is_there(): void
    {
        $memory = $this->memory(turns: 0);
        $this->append(['user slow: Switch to Ukrainian', 'user a: How are you?', 'assistant a: Well.']);
        $this->saidBefore(array_map(static fn (int $i): string => 'turn number ' . $i, range(1, 12)));

        $memory->before('', $this->model);
        $this->append(['assistant slow: It speaks Ukrainian.']);
        $history = $memory->before('', $this->model);

        self::assertCount(1, $this->model->summaries);
        self::assertStringEndsWith(
            "NEW TURNS:\nUser: How are you?\nAssistant: Well.\nUser: turn number 1\nAssistant: turn number 2\nUser: turn number 3\nAssistant: turn number 4",
            $this->model->summaries[0]->userMessage,
        );
        self::assertSame(['turn number 5', 'It speaks Ukrainian.'], [$history[1]['content'], $history[count($history) - 1]['content']]);
    }

    /** A provider was down for a while. Kept back until they have an answer, such messages would hold the summary for good. */
    #[Test]
    public function messages_without_an_answer_are_passed_over_without_a_summary(): void
    {
        $memory = $this->memory(turns: 0);
        $this->append(array_map(static fn (int $i): string => 'user m' . $i . ': message ' . $i, range(1, 14)));

        $history = $memory->before('', $this->model);

        self::assertSame([[], 16, 'message 7'], [$this->model->summaries, count($history), $history[0]['content']]);
        $this->append(['user again: message 15', 'assistant again: of 15']);
        self::assertSame('message 7', $memory->before('', $this->model)[0]['content'], 'and are not read once more');
    }

    /** @param list<string> $said "<role>: <text>", or "<role> <mark>: <text>" */
    private function append(array $said): void
    {
        foreach ($said as $turn) {
            [$who, $text] = explode(': ', $turn, 2);
            [$role, $mark] = explode(' ', $who . ' ');
            $this->conversation->append($role, $text, ['ref' => $mark]);
            usleep(1100);
        }
    }

    private function memory(int $turns = self::TURNS, bool $folds = true): ConversationMemory
    {
        $this->model = new PlayedModel(static fn (LlmRequest $request): LlmResponse => $folds
            ? new LlmResponse('{"summary":"a folded summary of the earlier turns","active_intent":"catching up"}', true)
            : new LlmResponse('', false, 'provider unreachable'));
        $memory = $this->osChat($this->model)['memory'];
        self::assertInstanceOf(ConversationMemory::class, $memory);
        $this->saidBefore($turns === 0 ? [] : array_map(static fn (int $i): string => 'turn number ' . $i, range(1, $turns)));

        return $memory;
    }
}
