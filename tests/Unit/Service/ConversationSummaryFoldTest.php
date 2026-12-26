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

    /** @var array<string, string> the words last said under each mark */
    private array $asked = [];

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
        self::assertStringContainsString('Conversation could not be summarised turns=8 waiting=16 provider=played model=played why=the provider failed', (string) file_get_contents($log), 'and somebody can see it');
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
     * Two messages of one side in a row reach a provider as one, and the model does what the first asks for. Told are
     * the answers, each after the words it answers, and a message only where it has none.
     *
     * @param list<string> $said
     * @param list<string> $told
     */
    #[Test]
    #[DataProvider('messagesAndAnswers')]
    public function each_message_is_told_with_its_own_answer(array $said, array $told): void
    {
        $memory = $this->memory(turns: 0);
        $this->append($said);

        self::assertSame($told, array_map(static fn (array $turn): string => $turn['role'] . ': ' . $turn['content'], $memory->before('', $this->model)));
    }

    /** @return iterable<string, array{list<string>, list<string>}> */
    public static function messagesAndAnswers(): iterable
    {
        yield 'from before answers kept the words: the answer is the next turn' => [
            ['user: one', 'user: two', 'assistant: of two', 'assistant: by itself', 'user: three'],
            ['user: one', self::NONE, 'user: two', 'assistant: of two', 'assistant: by itself', 'user: three', self::NONE],
        ];
        yield 'from the days when an answer kept the mark alone' => [
            ['user a: one', 'assistant a*: of one', 'user b: two', 'assistant b: of two'],
            ['user: one', 'assistant: of one', 'user: two', 'assistant: of two'],
        ];
        yield 'two pages that ask at once' => [
            ['user a: one', 'user b: two', 'assistant a: of one', 'assistant b: of two'],
            ['user: one', 'assistant: of one', 'user: two', 'assistant: of two'],
        ];
        yield 'words of the assistant that answer nothing' => [
            ['user a: broke', 'assistant: by itself', 'user b: two', 'assistant: by itself', 'assistant b: of two'],
            ['user: broke', self::NONE, 'assistant: by itself', 'assistant: by itself', 'user: two', 'assistant: of two'],
        ];
        yield 'a page that gives no marks' => [
            ['user -: next', 'assistant -: first', 'user -: next', 'assistant: by itself', 'assistant -: second', 'user -: back'],
            ['user: next', 'assistant: first', 'assistant: by itself', 'user: next', 'assistant: second', 'user: back', self::NONE],
        ];
        yield 'a request of such a page broke, and the next one was answered' => [
            ['user -: broke', 'user -: next', 'assistant -: of next'],
            ['user: broke', self::NONE, 'user: next', 'assistant: of next'],
        ];
        yield 'the same words twice from such a page, and the second request broke' => [
            ['user -: next', 'assistant -: first', 'user -: next'],
            ['user: next', 'assistant: first', 'user: next', self::NONE],
        ];
        yield 'the same words twice, and the second request broke' => [
            ['user a: next', 'assistant a: first', 'user b: next'],
            ['user: next', 'assistant: first', 'user: next', self::NONE],
        ];
        yield 'a question whether to go on, and what came of the yes' => [
            ['user a: one', 'assistant a: Go on?', 'user b: two', 'assistant b: of two', 'assistant a: of one'],
            ['user: one', 'assistant: Go on?', 'user: two', 'assistant: of two', 'user: one', 'assistant: of one'],
        ];
        yield 'sent once more after its answer, and broke' => [
            ['user a: one', 'assistant a: of one', 'user a: one', 'user b: two', 'assistant b: of two'],
            ['user: one', 'assistant: of one', 'user: two', 'assistant: of two'],
        ];
    }

    /**
     * Not told that a skill ran, the model takes its words for a promise of its own, and runs it again with the next message.
     *
     * @param array<string, string|null> $meta what the answer keeps of how it came about
     */
    #[Test]
    #[DataProvider('howAnswersCame')]
    public function an_answer_is_told_with_the_skill_it_comes_from(array $meta, string $note): void
    {
        $memory = $this->memory(turns: 0);
        foreach ([['asked' => 'one'], []] as $words) { // as answers are kept now, and as they were before they kept the words
            $this->conversation->append(ConversationStore::ROLE_USER, 'one');
            usleep(1100);
            $this->conversation->append(ConversationStore::ROLE_ASSISTANT, 'Done.', $meta + $words);
            usleep(1100);
        }

        self::assertSame(['one' . $note, 'Done.', 'one' . $note, 'Done.'], array_column($memory->before('', $this->model), 'content'));
    }

    /** @return iterable<string, array{array<string, string|null>, string}> */
    public static function howAnswersCame(): iterable
    {
        yield 'a skill' => [['decision' => 'executed', 'skill' => 'set-locale'], "\n\n[The skill `set-locale` was run for this message. The answer below is its result.]"];
        yield 'several' => [['decision' => 'executed', 'skill' => null], "\n\n[Skills were run for this message. The answer below is their result.]"];
        yield 'a window' => [['decision' => 'open_dialog', 'skill' => 'Calendar'], "\n\n[The skill `Calendar` was run for this message. The answer below is its result.]"];
        yield 'a skill that waits for a yes' => [['decision' => 'needs_confirmation', 'skill' => 'sell-the-house'], ''];
        yield 'the model itself' => [['decision' => 'answer', 'skill' => null], ''];
    }

    /** Ids share their first part, the time, and the rest is random: an answer's may be above the next message's, or below its own one's. */
    #[Test]
    #[TestWith(['-7fff-bfff-ffffffffffff', 'a'])]
    #[TestWith(['-7000-8000-000000000000', 'a'])]
    #[TestWith(['-7000-8000-000000000000', ''])]
    public function an_answer_of_the_same_millisecond_is_told_once_with_its_message(string $rest, string $mark): void
    {
        $memory = $this->memory(turns: 0);
        $asked = $this->conversation->append(ConversationStore::ROLE_USER, 'one', ['ref' => $mark]);
        $answer = $this->conversation->append(ConversationStore::ROLE_ASSISTANT, 'of one', ['ref' => $mark, 'asked' => 'one']);
        $message = $this->conversation->append(ConversationStore::ROLE_USER, 'two', ['ref' => 'b']);
        foreach ([$asked => '-7aaa-9aaa-aaaaaaaaaaaa', $answer => $rest] as $id => $of) {
            $this->chatOrm->getQueryAdapter()->execute('UPDATE os_conversation_turn SET id = :same WHERE id = :id', ['same' => substr($message, 0, 13) . $of, 'id' => $id]);
        }

        self::assertSame(['one', 'of one'], array_column($memory->before($message, $this->model), 'content'));
    }

    /**
     * Wherever the fold ends, a message and its answer are told together and once: to the summary, or word for word.
     * A message alone would stay in the summary as the person's present wish, though it was done long ago.
     *
     * @param list<string> $said
     * @param int $old how many of them are old enough to be folded, after six other turns
     * @param string $folded what the summary is told of them
     * @param list<string> $told and what is told word for word
     */
    #[Test]
    #[TestWith([['user: Speak Ukrainian', 'assistant: Done.'], 1, '', ['Speak Ukrainian', 'Done.']])]
    #[TestWith([['user: Speak Ukrainian', 'assistant: Done.'], 2, "\nUser: Speak Ukrainian\nAssistant: Done.", []])]
    #[TestWith([['user a: Speak Ukrainian', 'user b: Make it dark', 'assistant b: Dark.', 'assistant a: Done.'], 1, '', ['Make it dark', 'Dark.', 'Speak Ukrainian', 'Done.']])]
    #[TestWith([['user a: Speak Ukrainian', 'user b: Make it dark', 'assistant b: Dark.', 'assistant a: Done.'], 2, '', ['Make it dark', 'Dark.', 'Speak Ukrainian', 'Done.']])]
    #[TestWith([['user a: Speak Ukrainian', 'user b: Make it dark', 'assistant b: Dark.', 'assistant a: Done.'], 3, "\nUser: Make it dark\nAssistant: Dark.", ['Speak Ukrainian', 'Done.']])]
    #[TestWith([['user a: Speak Ukrainian', 'user b: Make it dark', 'assistant b: Dark.', 'assistant a: Done.'], 4, "\nUser: Make it dark\nAssistant: Dark.\nUser: Speak Ukrainian\nAssistant: Done.", []])]
    #[TestWith([['user a: Speak Ukrainian', 'assistant: by itself', 'assistant a: Done.'], 2, "\nAssistant: by itself", ['Speak Ukrainian', 'Done.']])]
    public function a_message_and_its_answer_are_folded_together_or_not_at_all(array $said, int $old, string $folded, array $told): void
    {
        $memory = $this->memory(turns: 6);
        $this->append($said);
        $this->append(array_map(static fn (int $i): string => 'assistant: later ' . $i, range(1, 8 - count($said) + $old)));

        $history = $memory->before('', $this->model);

        self::assertStringEndsWith("NEW TURNS:\nUser: turn number 1\nAssistant: turn number 2\nUser: turn number 3\nAssistant: turn number 4\nUser: turn number 5\nAssistant: turn number 6" . $folded, $this->model->summaries[0]->userMessage);
        self::assertSame([...$told, 'later 1'], array_column(array_slice($history, 1, count($told) + 1), 'content'));
    }

    /**
     * It may be in work on another page: "nobody answered" would be untrue, and a wish that was met would stay in the
     * summary. Told alone, an answer like "42" would answer nothing the model knows of.
     */
    #[Test]
    public function an_answer_that_comes_long_after_its_message_brings_the_words_along(): void
    {
        $memory = $this->memory(turns: 0);
        $this->append(['user slow: What is six by seven?', 'user a: How are you?', 'assistant a: Well.']);
        $this->saidBefore(array_map(static fn (int $i): string => 'turn number ' . $i, range(1, 12)));

        $memory->before('', $this->model);
        $this->append(['assistant slow: 42']);
        $history = $memory->before('', $this->model);

        self::assertCount(1, $this->model->summaries);
        self::assertStringEndsWith(
            "NEW TURNS:\nUser: How are you?\nAssistant: Well.\nUser: turn number 1\nAssistant: turn number 2\nUser: turn number 3\nAssistant: turn number 4",
            $this->model->summaries[0]->userMessage,
        );
        self::assertSame(['turn number 5', 'turn number 12', 'What is six by seven?', '42'], array_column([$history[1], ...array_slice($history, -3)], 'content'));
    }

    /** The first of 30 turns is answered by the last one, and a fold reads twenty. */
    #[Test]
    public function an_answer_beyond_what_a_fold_reads_brings_the_words_along(): void
    {
        $memory = $this->memory(turns: 0);
        $this->append(['user slow: What is six by seven?']);
        $this->saidBefore(array_map(static fn (int $i): string => 'turn number ' . $i, range(1, 28)));
        $this->append(['assistant slow: 42']);

        $history = $memory->before('', $this->model);

        self::assertStringContainsString("NEW TURNS:\nUser: turn number 1\n", $this->model->summaries[0]->userMessage);
        self::assertSame(['turn number 28', 'What is six by seven?', '42'], array_column(array_slice($history, -3), 'content'));
    }

    /** A provider was down for a while. Kept back until they have an answer, such messages would hold the summary for good. */
    #[Test]
    public function messages_without_an_answer_are_passed_over_without_a_summary(): void
    {
        $memory = $this->memory(turns: 0);
        $this->append(array_map(static fn (int $i): string => 'user m' . $i . ': message ' . $i, range(1, 14)));

        $history = $memory->before('', $this->model);

        self::assertSame([[], 18, 'message 6'], [$this->model->summaries, count($history), $history[0]['content']]);
        $this->append(['user again: message 15', 'assistant again: of 15']);
        self::assertSame('message 6', $memory->before('', $this->model)[0]['content'], 'and are not read once more');
    }

    /**
     * Stored as the chat stores them: an answer keeps the mark and the words of its message.
     *
     * @param list<string> $said "<role> <mark>: <text>", with "-" for no mark; "<role>: <text>" is a turn from before
     *                           answers kept the words, or one that answers nothing, "<mark>*" a mark without the words
     */
    private function append(array $said): void
    {
        foreach ($said as $turn) {
            [$who, $text] = explode(': ', $turn, 2);
            [$role, $mark] = explode(' ', $who . ' ');
            if ($role === ConversationStore::ROLE_USER) {
                $this->asked[$mark] = $text;
            }
            $this->conversation->append($role, $text, [
                'ref' => trim($mark, '-*'),
                ...($role === ConversationStore::ROLE_ASSISTANT && trim($mark, '*') === $mark && $mark !== '' ? ['asked' => $this->asked[$mark]] : []),
            ]);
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
