<?php

declare(strict_types=1);

namespace Semitexa\Os\Tests\Unit\Service;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Os\Application\Service\OsUpdatesSkill;

/** What the assistant is told about updates: the report has the facts, the skill the words. */
final class OsUpdatesSkillTest extends TestCase
{
    private const array END = ['', 'All of it: say "open updates" for the Updates window.'];

    #[Test]
    public function it_says_which_release_is_installed_and_what_the_last_run_did(): void
    {
        $run = ['id' => 'r1', 'started_at' => '2026-12-24T08:13:00.000000Z', 'kind' => 'auto-deploy', 'actor' => null, 'outcome' => 'failed', 'failed_stage' => 'migrate', 'deltas' => 1, 'patches' => 0, 'duration_ms' => 1200];

        self::assertSame([
            'Updater: semitexa/update 2026.12.24.0813.',
            'Installed release: 2026.12.24 (31 packages).',
            // verify:accept-test-change the moment is told as the Updates window tells it, no longer as the journal writes it
            'Last run: 24 Dec 2026, 08:13 UTC — failed @ migrate (auto-deploy).',
            '',
            'Recent changes:',
            '  semitexa/core  — → 2026.12.24.0813',
            '',
            "What's new:",
            '  semitexa/core 2026.12.24.0813',
            '    Faster start.',
            ...self::END,
        ], self::lines('2026.12.24.0813', ['2026.12.24'], $run));
    }

    #[Test]
    public function packages_of_several_releases_are_called_mixed(): void
    {
        self::assertSame('Installed from several releases: 2026.12.17, 2026.12.24 (31 packages).', self::lines('2026.12.24.0813', ['2026.12.17', '2026.12.24'])[1]);
    }

    #[Test]
    public function where_nothing_came_from_a_release_it_says_so(): void
    {
        self::assertSame(['Updater: semitexa/update (dev workspace).', 'Installed release: — (31 packages).', 'Last run: never recorded.', ...self::END], self::lines(null, []));
    }

    /** The others are given their report: this one reads what this project has. */
    #[Test]
    public function it_reports_on_this_project(): void
    {
        self::assertStringStartsWith('Updater: semitexa/update ', new OsUpdatesSkill()->invoke([]));
    }

    /**
     * @param list<string> $dates
     * @param array{id: string, started_at: string, kind: string, actor: ?string, outcome: string, failed_stage: ?string, deltas: int, patches: int, duration_ms: ?int}|null $run
     * @return list<string> the lines it says; the changes and the notes come with a run
     */
    private static function lines(?string $updater, array $dates, ?array $run = null): array
    {
        return explode("\n", OsUpdatesSkill::text([
            'updater_version' => $updater, 'packages' => 31, 'release_dates' => $dates,
            'last_run' => $run, 'runs' => $run === null ? [] : [$run],
            'changes' => $run === null ? [] : [['at' => $run['started_at'], 'package' => 'semitexa/core', 'from' => null, 'to' => '2026.12.24.0813', 'outcome' => $run['outcome']]],
            'notes' => $run === null ? [] : [['package' => 'semitexa/core', 'version' => '2026.12.24.0813', 'date' => null, 'body' => 'Faster start.']],
        ]));
    }
}
