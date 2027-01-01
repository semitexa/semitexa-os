<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Service;

/**
 * What a yes goes on from: the message that began it, and what had run before the question. It is kept in the
 * conversation beside the question, on the server, so the page says yes to a step and brings no results of its own.
 */
final readonly class WaitingStep
{
    /** @param string $turnId the message that began it all */
    public function __construct(
        public string $turnId,
        public SkillTrail $ran,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['turn' => $this->turnId, 'ran' => $this->ran->toArray()];
    }

    /** What {@see toArray()} wrote; null for anything else. */
    public static function from(mixed $kept): ?self
    {
        return is_array($kept) && is_string($kept['turn'] ?? null) ? new self($kept['turn'], SkillTrail::from($kept['ran'] ?? null)) : null;
    }
}
