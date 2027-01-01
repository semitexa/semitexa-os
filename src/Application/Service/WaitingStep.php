<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Service;

/**
 * A step the assistant asked the person about, with what had run before it: what a yes goes on from. It is kept in the
 * conversation beside the question, on the server, so the page says yes to a step and brings no results of its own.
 */
final readonly class WaitingStep
{
    /**
     * @param string $turnId the message that began it all
     * @param array<string, mixed> $arguments
     */
    public function __construct(
        public string $turnId,
        public string $skill,
        public array $arguments,
        public SkillTrail $ran,
    ) {
    }

    /**
     * Whether it is this very call that the person was asked about.
     *
     * @param array<string, mixed> $arguments
     */
    public function is(string $skill, array $arguments): bool
    {
        return $this->skill === $skill && SkillTrail::sameArguments($this->arguments, $arguments);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['turn' => $this->turnId, 'skill' => $this->skill, 'arguments' => $this->arguments, 'ran' => $this->ran->toArray()];
    }

    /** What {@see toArray()} wrote; null for anything else. */
    public static function from(mixed $kept): ?self
    {
        if (!is_array($kept) || !is_string($kept['turn'] ?? null) || !is_string($kept['skill'] ?? null) || !is_array($kept['arguments'] ?? null)) {
            return null;
        }
        /** @var array<string, mixed> $arguments a JSON object, as it was written */
        $arguments = $kept['arguments'];

        return new self($kept['turn'], $kept['skill'], $arguments, SkillTrail::from($kept['ran'] ?? null));
    }
}
