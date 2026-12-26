<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Service;

use Semitexa\Assistant\Domain\Enum\PlannerResponseType;
use Semitexa\Assistant\Domain\Model\PlannerResponse;
use Semitexa\Core\Log\FallbackErrorLogger;
use Semitexa\Llm\Domain\Contract\LlmProviderInterface;
use Semitexa\Llm\Domain\Contract\SupportsConnectionsInterface;
use Semitexa\Llm\Domain\Enum\LlmFailure;
use Semitexa\Llm\Domain\Model\LlmResponse;
use Semitexa\Os\Domain\Enum\IntentDecision;
use Semitexa\Os\Domain\Model\IntentOutcome;

/**
 * What the chat says when its model cannot be asked, or was asked and gave no answer: why, in words a person can use.
 * Where the model is and what its provider wrote is in the log alone: a site's admin talks to the platform's model.
 */
final class ModelAtHand
{
    /** The answer to $intent when the model cannot be asked; null when it can. */
    public static function otherwise(LlmProviderInterface $provider, string $intent): ?IntentOutcome
    {
        $why = $provider instanceof SupportsConnectionsInterface
            ? $provider->refusal()
            : ($provider->healthCheck() ? null : LlmFailure::Network);
        if ($why === null) {
            return null;
        }

        self::log('The language model cannot be asked', $why, $provider);

        return new IntentOutcome(
            intent: $intent,
            decision: IntentDecision::Error,
            message: self::words($why),
            error: 'The language model cannot be asked: ' . $why->value,
            providerName: $provider->name(),
            providerModel: $provider->model(),
        );
    }

    /** How a turn goes on when the model was asked and failed: with a refusal that says why. */
    public static function failed(LlmProviderInterface $provider, LlmResponse $response): PlannerResponse
    {
        self::log('The language model gave no answer', $response->failure, $provider, ['error' => $response->error]);

        return new PlannerResponse(type: PlannerResponseType::Refuse, reason: 'The language model gave no answer.', message: self::words($response->failure));
    }

    private static function words(?LlmFailure $why): string
    {
        return match ($why) {
            LlmFailure::Unauthorized => OsReplies::say('model.key-refused', [], 'The AI provider does not accept the key it is given. The server’s owner can change it in AI providers.'),
            LlmFailure::Unconfigured => OsReplies::say('model.not-set-up', [], 'No language model answers with these settings: there is no key, or the provider does not know the model. The server’s owner can connect one in AI providers.'),
            LlmFailure::NoCredit, LlmFailure::QuotaExhausted => OsReplies::say('model.used-up', [], 'The account at the AI provider is used up: no credit is left, or no more is allowed for today. The server’s owner can add some there or use another connection in AI providers.'),
            LlmFailure::Refused, LlmFailure::BadRequest, LlmFailure::Malformed => OsReplies::say('model.no-answer', [], 'My language model gave no answer to this. Try to say it in other words.'),
            default => OsReplies::say('model.unreachable', [], 'I cannot reach my language model right now. Please try again in a minute.'),
        };
    }

    /** @param array<string, string|null> $more */
    private static function log(string $what, ?LlmFailure $why, LlmProviderInterface $provider, array $more = []): void
    {
        FallbackErrorLogger::log($what, ['why' => $why->value ?? 'unknown', 'provider' => $provider->name(), 'model' => $provider->model(), 'address' => $provider->baseUrl()] + $more);
    }
}
