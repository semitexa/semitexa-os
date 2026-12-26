<?php

declare(strict_types=1);

namespace Semitexa\Os\Tests\Fixtures;

use Semitexa\Llm\Domain\Contract\LlmProviderInterface;
use Semitexa\Llm\Domain\Model\LlmRequest;
use Semitexa\Llm\Domain\Model\LlmResponse;

/** A model a test plays: every request goes to its closure, the one for a summary too. */
final class PlayedModel implements LlmProviderInterface
{
    /** @var list<LlmRequest> what it was asked for summaries, in order */
    public array $summaries = [];

    /** @param \Closure(LlmRequest): LlmResponse $answers */
    public function __construct(private readonly \Closure $answers)
    {
    }

    public function complete(LlmRequest $request): LlmResponse
    {
        if (str_contains($request->userMessage, "NEW TURNS:\n")) {
            $this->summaries[] = $request;
        }
        // The question is stored before it and the answer after it: ids of one millisecond are in no order.
        usleep(1100);

        return ($this->answers)($request);
    }

    public function name(): string
    {
        return 'played';
    }

    public function baseUrl(): string
    {
        return '';
    }

    public function model(): string
    {
        return 'played';
    }

    public function healthCheck(): bool
    {
        return true;
    }
}
