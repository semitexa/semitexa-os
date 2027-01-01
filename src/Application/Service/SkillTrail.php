<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Service;

use Semitexa\Assistant\Domain\Model\ExecutionResult;

/**
 * The skills one turn of the chat has run, in order, and how the planner and the person are told.
 *
 * A turn may end before its work does: a step fails, the next one waits for an approval, the assistant asks
 * something. The chat is all that stays of the turn, for the person and for the planner, which reads it on the
 * next one. What was done and is not written there is done a second time.
 */
final readonly class SkillTrail
{
    /** Cap on how much of a skill's output is fed back as an observation. */
    private const OBSERVATION_MAX_CHARS = 1500;

    /**
     * @param list<array{skill: string, arguments: array<string, mixed>, result: ExecutionResult}> $steps
     * @param int $before how many of them ran before a question to the person, which the shell has been told of
     */
    public function __construct(private array $steps = [], private int $before = 0)
    {
    }

    /** @param array<string, mixed> $arguments */
    public function with(string $skill, array $arguments, ExecutionResult $result): self
    {
        return new self([...$this->steps, ['skill' => $skill, 'arguments' => $arguments, 'result' => $result]], $this->before);
    }

    public function count(): int
    {
        return count($this->steps);
    }

    /**
     * Whether this very call is among them, whichever way it went, and nothing has been changed since.
     *
     * @param \Closure(string): bool $changes whether a skill of this name changes anything
     */
    public function has(string $skill, mixed $arguments, \Closure $changes): bool
    {
        foreach (array_reverse($this->steps) as $step) {
            if ($step['skill'] === $skill && self::sameArguments($step['arguments'], $arguments)) {
                return true;
            }
            if ($changes($step['skill']) && $step['result']->isSuccess()) {
                return false;
            }
        }

        return false;
    }

    /** Arguments come from a model, a page and a stored answer, and each writes the keys in an order of its own. */
    public static function sameArguments(mixed $one, mixed $other): bool
    {
        return self::sorted($one) === self::sorted($other);
    }

    private static function sorted(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        ksort($value);

        return array_map(self::sorted(...), $value);
    }

    public function last(): ?ExecutionResult
    {
        return $this->steps === [] ? null : $this->steps[count($this->steps) - 1]['result'];
    }

    /** @return list<array{skill: string, arguments: array<string, mixed>}> */
    public function pipeline(): array
    {
        return array_map(
            static fn (array $step): array => ['skill' => $step['skill'], 'arguments' => $step['arguments']],
            $this->steps,
        );
    }

    /** @return list<array{skill: string, arguments: array<string, mixed>}> the steps that went well, since the last question to the person */
    public function done(): array
    {
        return (new self(array_values(array_filter(array_slice($this->steps, $this->before), static fn (array $step): bool => $step['result']->isSuccess()))))->pipeline();
    }

    /** @return list<array<string, mixed>> as {@see from()} reads them: what the planner is told of each, and no more */
    public function toArray(): array
    {
        return array_map(static fn (array $step): array => [
            'skill' => $step['skill'],
            'arguments' => $step['arguments'],
            'exit_code' => $step['result']->exitCode,
            'output' => self::cut($step['result']->output),
            'error' => $step['result']->error === null ? null : self::cut($step['result']->error),
        ], $this->steps);
    }

    public static function from(mixed $kept): self
    {
        $trail = new self();
        foreach (is_array($kept) ? $kept : [] as $step) {
            if (!is_array($step) || !is_string($step['skill'] ?? null) || !is_array($step['arguments'] ?? null) || !is_int($step['exit_code'] ?? null)) {
                continue;
            }
            /** @var array<string, mixed> $arguments a JSON object, as it was written */
            $arguments = $step['arguments'];
            $trail = $trail->with($step['skill'], $arguments, new ExecutionResult(
                skill: $step['skill'],
                exitCode: $step['exit_code'],
                output: is_string($step['output'] ?? null) ? $step['output'] : '',
                approved: true,
                error: is_string($step['error'] ?? null) ? $step['error'] : null,
            ));
        }

        return new self($trail->steps, $trail->count());
    }

    private static function cut(string $said): string
    {
        return mb_strlen($said) > self::OBSERVATION_MAX_CHARS ? mb_substr($said, 0, self::OBSERVATION_MAX_CHARS) . "\n…(truncated)" : $said;
    }

    /** The running progress note fed back to the planner: every step's output, or why it failed, bounded. */
    public function observations(): string
    {
        return implode("\n\n", array_map(static function (array $step): string {
            $succeeded = $step['result']->isSuccess();
            $said = self::cut($succeeded ? trim($step['result']->output) : self::failure($step['result']));

            return $succeeded
                ? "Result of skill `{$step['skill']}`:\n" . ($said === '' ? '(the skill produced no output)' : $said)
                : "The skill `{$step['skill']}` failed with: " . ($said === '' ? 'unknown error' : $said);
        }, $this->steps));
    }

    /**
     * What the steps said, for a turn that ends with them: a single skill speaks for itself, of several each stands
     * under its name. A step that failed says so, and those a stopped chain did not reach are named.
     *
     * @param list<string> $notRun
     */
    public function report(array $notRun = []): string
    {
        if (count($this->steps) === 1 && $notRun === []) {
            return self::said($this->steps[0]['result']);
        }

        $parts = array_map(
            static fn (array $step): string => '» ' . $step['skill'] . "\n" . self::said($step['result']),
            $this->steps,
        );
        if ($notRun !== []) {
            $parts[] = OsReplies::say('chain.not_run', ['skills' => implode(', ', $notRun)], 'Not run: {{skills}}.');
        }

        return implode("\n\n", $parts);
    }

    /** $text, for a turn that ends with something else, after a line on what had been run by then. */
    public function before(string $text): string
    {
        $done = [];
        $failed = [];
        foreach ($this->steps as $step) {
            if ($step['result']->isSuccess()) {
                $done[] = $step['skill'];
            } else {
                $failed[] = $step['skill'];
            }
        }
        $line = [];
        if ($done !== []) {
            $line[] = OsReplies::say('chain.done', ['skills' => implode(', ', $done)], 'Already done: {{skills}}.');
        }
        if ($failed !== []) {
            $line[] = OsReplies::say('chain.failed', ['skills' => implode(', ', $failed)], 'Failed: {{skills}}.');
        }

        return $line === [] ? $text : trim(implode(' ', $line) . "\n\n" . $text);
    }

    private static function said(ExecutionResult $result): string
    {
        if ($result->isSuccess()) {
            return trim($result->output);
        }
        $why = self::failure($result);

        return OsReplies::say('chain.step_failed', ['error' => $why === '' ? OsReplies::say('chain.no_reason', [], 'it gave no reason') : $why], '(failed) {{error}}');
    }

    /** Why a step failed: its error, or what it printed when it named none (a console command that exits with 1). */
    private static function failure(ExecutionResult $result): string
    {
        $error = trim((string) $result->error);

        return $error === '' ? trim($result->output) : $error;
    }
}
