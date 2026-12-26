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
        $answers = self::answers($turns);
        $told = self::context($summary);
        foreach ($turns as $i => $turn) {
            $told[] = self::words($turn);
            if ($turn['role'] === ConversationStore::ROLE_USER && !isset($answers[$i])) {
                $told[] = ['role' => ConversationStore::ROLE_ASSISTANT, 'content' => self::NO_ANSWER];
            }
        }

        return $told;
    }

    /**
     * Where each message has its answer, both as places among $turns; one that has none there is not listed. An
     * answer carries the mark of its message, and may stand further on: two pages can ask at once, and the weaver
     * speaks in between. For a message without a mark it is the turn right after it.
     *
     * @param list<SpokenTurn> $turns oldest first
     * @return array<int, int>
     */
    private static function answers(array $turns): array
    {
        $answers = $marked = [];
        foreach (array_reverse($turns, true) as $i => $turn) {
            if ($turn['role'] === ConversationStore::ROLE_ASSISTANT) {
                $marked[$turn['ref']] = $i;
                continue;
            }
            $next = ($turns[$i + 1]['role'] ?? '') === ConversationStore::ROLE_ASSISTANT ? $i + 1 : null;
            $answer = $turn['ref'] !== '' ? $marked[$turn['ref']] ?? null : $next;
            if ($answer !== null) {
                $answers[$i] = $answer;
            }
        }

        return $answers;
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

        $said = self::withAnswers($waiting, $old);
        if ($said !== []) {
            $folded = (new ConversationSummarizer())->summarize(self::summarizing($provider), $summary['summary'], $summary['active_intent'], $said);
            if (!$folded['changed']) {
                FallbackErrorLogger::log('Conversation could not be summarised', ['turns' => $old, 'waiting' => count($waiting), 'provider' => $provider->name(), 'model' => $provider->model()]);

                return $summary;
            }
            $summary = ['summary' => $folded['summary'], 'active_intent' => $folded['active_intent'], 'covered_through_id' => ''];
        }
        $summary['covered_through_id'] = $waiting[$old - 1]['id'];
        $this->summaries->save($summary['summary'], $summary['active_intent'], $summary['covered_through_id']);

        return $summary;
    }

    /**
     * What the summary is told of the $old oldest turns: each message with its answer, also when that is among the
     * newer ones, where it is told once more. A message without one is left out: the summary would keep it as what
     * the person still asks for, or say that nobody answered while its request is still running elsewhere.
     *
     * @param list<SpokenTurn> $waiting oldest first
     * @return list<array{role: string, content: string}>
     */
    private static function withAnswers(array $waiting, int $old): array
    {
        $answers = self::answers($waiting);
        $said = [];
        foreach (array_slice($waiting, 0, $old) as $i => $turn) {
            if ($turn['role'] === ConversationStore::ROLE_USER && !isset($answers[$i])) {
                continue;
            }
            $said[] = self::words($turn);
            if (isset($answers[$i]) && $answers[$i] >= $old) {
                $said[] = self::words($waiting[$answers[$i]]);
            }
        }

        return $said;
    }

    /**
     * @param SpokenTurn $turn
     * @return array{role: string, content: string}
     */
    private static function words(array $turn): array
    {
        return ['role' => $turn['role'], 'content' => $turn['text']];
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
        return $provider instanceof RemoteOllamaProvider || $provider instanceof GeminiProvider
            ? $provider->withLimits(60, 1, maxTokens: (new ConversationSummarizer())->maxTokens(), thinking: false)
            : $provider;
    }
}
