<?php

declare(strict_types=1);

namespace Semitexa\Os\Tests\Fixtures;

use Semitexa\Llm\Domain\Contract\LlmProviderInterface;
use Semitexa\Llm\Domain\Contract\SupportsToolCallingInterface;
use Semitexa\Llm\Domain\Model\LlmRequest;
use Semitexa\Llm\Domain\Model\LlmResponse;

/** A model that takes the skills as tools, as Claude, Gemini and ChatGPT do: it calls what the test lines up, one a request. */
final class PlayedToolModel implements LlmProviderInterface, SupportsToolCallingInterface
{
    /** @var list<LlmRequest> */
    public array $asked = [];

    /** @param list<array{0: string, 1?: array<string, mixed>}|string|null> $calls a tool's name and its arguments; a string = it writes that; null = it cannot answer */
    public function __construct(private array $calls)
    {
    }

    public function complete(LlmRequest $request): LlmResponse
    {
        $this->asked[] = $request;
        // The question is stored before it and the answer after it: ids of one millisecond are in no order.
        usleep(1100);
        $call = array_shift($this->calls);

        return match (true) {
            $call === null => new LlmResponse('', false, 'overloaded'),
            is_string($call) => new LlmResponse($call, true),
            default => new LlmResponse('', true, toolCall: ['name' => $call[0], 'arguments' => $call[1] ?? []]),
        };
    }

    /** @return list<string> the tools of the $n-th request */
    public function toolsOf(int $n): array
    {
        return array_map(static fn (array $tool): string => is_string($tool['name'] ?? null) ? $tool['name'] : '', $this->asked[$n]->tools);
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
