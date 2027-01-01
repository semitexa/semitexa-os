<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Service;

use Semitexa\Assistant\Domain\Enum\PlannerResponseType;
use Semitexa\Assistant\Domain\Model\PlannerResponse;
use Semitexa\Core\Log\FallbackErrorLogger;
use Semitexa\Llm\Application\Service\Failover\FailoverProvider;
use Semitexa\Llm\Application\Service\GeminiProvider;
use Semitexa\Llm\Application\Service\RemoteOllamaProvider;
use Semitexa\Llm\Domain\Contract\LlmProviderInterface;
use Semitexa\Llm\Domain\Contract\SupportsConnectionsInterface;
use Semitexa\Llm\Domain\Contract\SupportsToolCallingInterface;
use Semitexa\Llm\Domain\Enum\LlmFailure;
use Semitexa\Llm\Domain\Model\LlmResponse;
use Semitexa\Os\Domain\Enum\IntentDecision;
use Semitexa\Os\Domain\Model\IntentOutcome;

/**
 * The model a task of the console was given: what it can do, which goes by the one that is asked first when there are
 * reserves behind it (LLM_FALLBACK, LLM_ROUTE_*). And what the chat says when that model cannot be asked, or was asked and gave no answer: why, in words a person can use.
 * Where the model is and what its provider wrote is in the log alone: a site's admin talks to the platform's model.
 */
final class ModelAtHand
{
    private const string NO_ANSWER = 'The language model gave no answer.';

    /** @return non-empty-list<LlmProviderInterface> whoever may answer: the one that is asked first, then its reserves */
    public static function all(LlmProviderInterface $provider): array
    {
        return $provider instanceof FailoverProvider ? $provider->providers() : [$provider];
    }

    /** The one that is asked first. */
    public static function first(LlmProviderInterface $provider): LlmProviderInterface
    {
        return self::all($provider)[0];
    }

    /** Whether the answer is of the one that is asked first, and not of a reserve. */
    public static function firstAnswered(LlmProviderInterface $provider, LlmResponse $response): bool
    {
        $first = self::first($provider);

        return $first === $provider || $response->servedBy === $first->name() . ':' . $first->model();
    }

    /** $provider with these limits and no reasoning trace, its reserves too; as it is when it takes no limits. */
    public static function limited(LlmProviderInterface $provider, int $timeoutSeconds, int $maxRetries, ?int $maxTokens = null): LlmProviderInterface
    {
        return $provider instanceof FailoverProvider || $provider instanceof RemoteOllamaProvider || $provider instanceof GeminiProvider
            ? $provider->withLimits($timeoutSeconds, $maxRetries, $maxTokens, thinking: false)
            : $provider;
    }

    /** Whether it is given the skills as tools of its own: with no reserve that takes none, as that one would not be asked. */
    public static function takesSkills(LlmProviderInterface $provider): bool
    {
        return array_all(self::all($provider), static fn (LlmProviderInterface $model): bool => $model instanceof SupportsToolCallingInterface);
    }

    /** The answer to $intent when the model cannot be asked; null when it can. */
    public static function otherwise(LlmProviderInterface $provider, string $intent): ?IntentOutcome
    {
        $why = $provider instanceof SupportsConnectionsInterface || $provider instanceof FailoverProvider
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
        // With reserves behind the first choice it is one of them that failed, maybe alone: the first may be set aside.
        self::log('The language model gave no answer', $response->failure, $provider, ($response->servedBy === null ? [] : ['asked' => $response->servedBy]) + ['error' => $response->error]);

        return new PlannerResponse(type: PlannerResponseType::Refuse, reason: self::NO_ANSWER, message: self::words($response->failure));
    }

    /** Whether it is the word of {@see failed()}, and not of a model that refused. */
    public static function gaveNone(PlannerResponse $response): bool
    {
        return $response->type === PlannerResponseType::Refuse && $response->reason === self::NO_ANSWER;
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
