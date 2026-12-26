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

    /** @param list<array{skill: string, arguments: array<string, mixed>, result: ExecutionResult}> $steps */
    public function __construct(private array $steps = [])
    {
    }

    /** @param array<string, mixed> $arguments */
    public function with(string $skill, array $arguments, ExecutionResult $result): self
    {
        return new self([...$this->steps, ['skill' => $skill, 'arguments' => $arguments, 'result' => $result]]);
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

    /** @return list<array{skill: string, arguments: array<string, mixed>}> the steps that went well */
    public function done(): array
    {
        return (new self(array_values(array_filter($this->steps, static fn (array $step): bool => $step['result']->isSuccess()))))->pipeline();
    }

    /** The running progress note fed back to the planner: every step's output, or why it failed, bounded. */
    public function observations(): string
    {
        return implode("\n\n", array_map(static function (array $step): string {
            $succeeded = $step['result']->isSuccess();
            $said = $succeeded ? trim($step['result']->output) : self::failure($step['result']);
            if (mb_strlen($said) > self::OBSERVATION_MAX_CHARS) {
                $said = mb_substr($said, 0, self::OBSERVATION_MAX_CHARS) . "\n…(truncated)";
            }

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
