<?php

declare(strict_types=1);

namespace Semitexa\Os\Tests\Unit\Service;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Assistant\Domain\Model\ExecutionResult;
use Semitexa\Os\Application\Service\SkillTrail;

/** How a step that ran is told to the person and to the planner. A whole turn is ChatSaysWhatRanTest's. */
final class SkillTrailTest extends TestCase
{
    #[Test]
    public function a_failure_is_told_by_its_error_or_by_what_it_printed(): void
    {
        $told = [];
        foreach ([['Closed.', 'half a table'], ['', "No such page.\n"], ['', '']] as [$error, $output]) {
            $trail = $this->trail(['shut', 1, $output, $error === '' ? null : $error]);
            $told[] = [$trail->report(), $trail->observations()];
        }

        self::assertSame([
            ['(failed) Closed.', 'The skill `shut` failed with: Closed.'],
            ['(failed) No such page.', 'The skill `shut` failed with: No such page.'],
            ['(failed) it gave no reason', 'The skill `shut` failed with: unknown error'],
        ], $told);
    }

    #[Test]
    public function the_planner_reads_a_bounded_output_of_every_step(): void
    {
        $trail = $this->trail(['list', 0, str_repeat('я', 1501), null], ['clear', 0, " \n", null], ['sum', 0, "7\n", null]);

        self::assertSame(
            "Result of skill `list`:\n" . str_repeat('я', 1500) . "\n…(truncated)\n\nResult of skill `clear`:\n(the skill produced no output)\n\nResult of skill `sum`:\n7",
            $trail->observations(),
        );
    }

    /** A console command that exits with 1 names no error: what it printed is the reason, however long it is. */
    #[Test]
    public function what_a_failed_step_printed_is_bounded_for_the_planner_and_whole_for_the_person(): void
    {
        $printed = str_repeat('я', 1501);
        $trail = $this->trail(['shut', 1, $printed, null]);

        self::assertSame('The skill `shut` failed with: ' . str_repeat('я', 1500) . "\n…(truncated)", $trail->observations());
        self::assertSame('(failed) ' . $printed, $trail->report());
    }

    /** The shell does the second half of some: of one that failed there is none to do. */
    #[Test]
    public function what_went_well_is_told_without_what_failed(): void
    {
        $trail = $this->trail(['shut', 1, '', 'Closed.'], ['attach-folder', 0, 'Looking.', null], ['show-in-world', 0, '', null]);

        self::assertSame(['attach-folder', 'show-in-world'], array_column($trail->done(), 'skill'));
        self::assertSame(['shut', 'attach-folder', 'show-in-world'], array_column($trail->pipeline(), 'skill'));
    }

    /** @param array{string, int, string, ?string} ...$steps skill, exit code, output, error */
    private function trail(array ...$steps): SkillTrail
    {
        $trail = new SkillTrail();
        foreach ($steps as [$skill, $exitCode, $output, $error]) {
            $trail = $trail->with($skill, [], new ExecutionResult(skill: $skill, exitCode: $exitCode, output: $output, approved: true, error: $error));
        }

        return $trail;
    }
}
