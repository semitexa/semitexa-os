<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Service;

use Semitexa\Assistant\Application\Service\ConversationSummarizer;
use Semitexa\Core\Attribute\AsService;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Log\FallbackErrorLogger;
use Semitexa\Llm\Application\Service\GeminiProvider;
use Semitexa\Llm\Application\Service\RemoteOllamaProvider;
use Semitexa\Llm\Domain\Contract\LlmProviderInterface;

/**
 * What the model is told of the conversation with each new message: a rolling summary of what is old, then the
 * newest turns word for word, so a long dialogue stays cheap to replay without losing its thread.
 *
 * The newest turns are told whatever became of the summary. Counted from the summary on, the window ended at an
 * old turn as soon as the summary was late or could not be made. When that turn was the person's, a provider
 * joined it with every message after it, and the old request was done again instead of an answer: after "switch
 * to Ukrainian" each question was told that the language is switched (tk-os-chat-repeats-the-change-of-language).
 *
 * @phpstan-import-type Summary from ConversationSummaryStore
 * @phpstan-import-type SpokenTurn from ConversationStore
 */
#[AsService]
final class ConversationMemory
{
    /** The newest turns, which are not folded. Small on purpose: each is read again with every message. */
    private const LIVE_WINDOW = 8;

    /** Folding starts when this many wait beyond them: one summary call for several turns, not one after each. */
    private const FOLD_BATCH = 6;

    /** The most one call folds, and there is one call at most before an answer: a long backlog takes several messages. */
    private const FOLD_AT_ONCE = 12;

    /** The most that is told word for word while turns wait for a summary that is late: older ones are told by it, once it is made. */
    private const WINDOW = 18;

    /**
     * Stands among the newest turns where a message has no answer (its request broke, or is still running elsewhere).
     * Without it the message and the next one reach the model as one, and it does both, or only the old one.
     */
    private const NO_ANSWER = '[No answer was given to this message.]';

    #[InjectAsReadonly]
    protected ConversationStore $conversation;

    #[InjectAsReadonly]
    protected ConversationSummaryStore $summaries;

    /**
     * @param string $messageId the turn that is being answered now, which is not told here; '' = it could not be kept
     * @param LlmProviderInterface $provider writes the summary when there is something to fold
     * @return list<array{role: string, content: string}> oldest first
     */
    public function before(string $messageId, LlmProviderInterface $provider): array
    {
        $summary = $this->folded($this->summaries->get(), $messageId, $provider);
        $turns = $this->conversation->newestAfter($summary['covered_through_id'], self::WINDOW, $messageId);

        return [...self::context($summary), ...self::told($turns, self::NO_ANSWER)];
    }

    /**
     * $turns as the model is told them: each answer after the words it answers. The answer keeps those itself, so
     * the two stay together however they were stored: two pages ask at once, the weaver speaks in between, an
     * answer comes long after its message was folded, or has the smaller id of one millisecond.
     *
     * An answer that comes from a skill is told as one: the model took "Done — switched to Ukrainian." for a promise
     * of its own that nothing confirmed, and switched again instead of answering.
     *
     * @param list<SpokenTurn> $turns oldest first
     * @param string $noAnswer told where a message has no answer among $turns; '' = such a message is left out
     * @return list<array{role: string, content: string}>
     */
    private static function told(array $turns, string $noAnswer = ''): array
    {
        $person = static fn (string $words): array => ['role' => ConversationStore::ROLE_USER, 'content' => $words];
        $assistant = static fn (string $words): array => ['role' => ConversationStore::ROLE_ASSISTANT, 'content' => $words];
        $answered = array_map(self::message(...), array_filter($turns, static fn (array $turn): bool => $turn['role'] === ConversationStore::ROLE_ASSISTANT && $turn['asked'] !== ''));
        $told = [];
        foreach ($turns as $i => $turn) {
            // From before answers kept the words: the turn right after a message, with its mark or both with none, is its answer.
            $isAnsweredNext = ($turns[$i + 1]['asked'] ?? null) === '' && $turns[$i + 1]['ref'] === $turn['ref'];
            $answer = $turn['role'] === ConversationStore::ROLE_USER ? array_search(self::message($turn), $answered, true) : false;
            if ($answer !== false && $turn['ref'] === '') {
                // Sent again, a message keeps its mark. The same words without one are another message, for another answer.
                unset($answered[$answer]);
            }
            array_push($told, ...match (true) {
                $turn['role'] === ConversationStore::ROLE_ASSISTANT && $turn['asked'] === '' => [$assistant($turn['text'])],
                $turn['role'] === ConversationStore::ROLE_ASSISTANT => [$person($turn['asked'] . self::skillOf($turn)), $assistant($turn['text'])],
                $answer !== false => [],
                $isAnsweredNext => [$person($turn['text'] . self::skillOf($turns[$i + 1]))],
                $noAnswer === '' => [],
                default => [$person($turn['text']), $assistant($noAnswer)],
            });
        }

        return $told;
    }

    /**
     * Said on the person's side, where the results of skills are told in a turn too: on its own side the model would copy it.
     *
     * @param SpokenTurn $answer
     */
    private static function skillOf(array $answer): string
    {
        return match ($answer['ran']) {
            null => '',
            '' => "\n\n[Skills were run for this message. The answer below is their result.]",
            default => "\n\n[The skill `{$answer['ran']}` was run for this message. The answer below is its result.]",
        };
    }

    /**
     * What a message and its answers have in common: the mark its page gave it, or its words where it has none.
     *
     * @param SpokenTurn $turn
     */
    private static function message(array $turn): string
    {
        return $turn['ref'] !== '' ? $turn['ref'] : $turn['asked'];
    }

    /**
     * $summary with the oldest turns it does not cover folded in, when enough of them wait. When the model
     * cannot, it is returned as it was: nothing is recorded as covered, and the next message tries again.
     *
     * @param Summary $summary
     * @return Summary
     */
    private function folded(array $summary, string $messageId, LlmProviderInterface $provider): array
    {
        $waiting = $this->conversation->turnsAfter($summary['covered_through_id'], self::LIVE_WINDOW + self::FOLD_AT_ONCE, $messageId);
        $old = count($waiting) - self::LIVE_WINDOW;
        if ($old < self::FOLD_BATCH) {
            return $summary;
        }

        // Not between a message and the turn after it, most often its answer. A message without an answer is left out: it
        // would stay in the summary as what the person still asks for. An answer that comes later brings its words along.
        $old -= $waiting[$old - 1]['role'] === ConversationStore::ROLE_USER ? 1 : 0;
        $said = self::told(array_slice($waiting, 0, $old));
        if ($said !== []) {
            $folded = (new ConversationSummarizer())->summarize(self::summarizing($provider), $summary['summary'], $summary['active_intent'], $said);
            if (!$folded['changed']) {
                FallbackErrorLogger::log('Conversation could not be summarised', ['turns' => $old, 'waiting' => count($waiting), 'provider' => $provider->name(), 'model' => $provider->model(), 'why' => $folded['why']]);

                return $summary;
            }
            $summary = ['summary' => $folded['summary'], 'active_intent' => $folded['active_intent'], 'covered_through_id' => ''];
        }
        $summary['covered_through_id'] = $waiting[$old - 1]['id'];
        $this->summaries->save($summary['summary'], $summary['active_intent'], $summary['covered_through_id']);

        return $summary;
    }

    /**
     * The summary as one leading message of the person's side, none when nothing is summarised yet. A history
     * turn, not a part of the system prompt: that one stays the same for every message, and is cached.
     *
     * @param Summary $summary
     * @return list<array{role: string, content: string}>
     */
    private static function context(array $summary): array
    {
        $text = trim($summary['summary']);
        $intent = trim($summary['active_intent']);
        if ($text === '' && $intent === '') {
            return [];
        }

        return [[
            'role' => ConversationStore::ROLE_USER,
            'content' => "[Summary of the earlier conversation]\n" . ($text !== '' ? $text : '(nothing notable yet)')
                . ($intent !== '' ? "\n\n[The user's current focus]\n" . $intent : ''),
        ]];
    }

    /** $provider with an answer no longer than a summary needs and its reasoning trace off, where it can do that. */
    private static function summarizing(LlmProviderInterface $provider): LlmProviderInterface
    {
        $first = ModelAtHand::first($provider);

        return $first instanceof RemoteOllamaProvider || $first instanceof GeminiProvider
            ? ModelAtHand::limited($provider, 60, 1, (new ConversationSummarizer())->maxTokens())
            : $provider;
    }
}
