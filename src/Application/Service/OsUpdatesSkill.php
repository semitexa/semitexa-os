<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Service;

use Semitexa\Core\Tool\AsTool;
use Semitexa\Core\Tool\PartOfApp;
use Semitexa\Core\Tool\ToolConfirmation;
use Semitexa\Core\Tool\ToolArgumentPolicy;
use Semitexa\Core\Tool\ToolInterface;
use Semitexa\Core\Tool\ToolCall;
use Semitexa\Core\Tool\ToolResult;

/**
 * Chat-channel companion of the Updates UI-skill: a read-only text digest of
 * the update state — release set, last run, recent version changes and their
 * release notes. Answers "what's new?" inline without raising a dialog.
 *
 * @phpstan-import-type Report from UpdatesReport
 */
#[PartOfApp(UpdatesSkill::class)]
#[AsTool(
    name: 'os:updates',
    summary: 'Report the update state: installed release set, last update run, recent changes and release notes.',
    useWhen: 'The user asks in chat what is new, what version is installed, whether updates ran, or what changed recently.',
    destructive: false,
    confirmation: ToolConfirmation::Never,
    argumentPolicy: ToolArgumentPolicy::None,
    surfaces: ['web'],
    // What the Updates app shows, and as much the install's.
    operatorOnly: true,
)]
final class OsUpdatesSkill implements ToolInterface
{
    public function call(array $arguments, ToolCall $call): ToolResult
    {
        return ToolResult::text($this->invoke($arguments));
    }

    /** @param array<string, mixed> $arguments */
    public function invoke(array $arguments): string
    {
        return self::text((new UpdatesReport())->build(historyLimit: 5));
    }

    /** @param Report $report */
    public static function text(array $report): string
    {
        $lines = ['Semitexa OS — updates'];
        $lines[] = '─────────────────────';
        $lines[] = 'Updater     : semitexa/update ' . ((string) ($report['updater_version'] ?? '') ?: '(dev workspace)');
        $lines[] = 'Release set : ' . (count($report['release_dates']) > 1 ? 'mixed: ' : '') . (implode(', ', $report['release_dates']) ?: 'n/a')
            . ' (' . $report['packages'] . ' packages)';

        $lastRun = $report['last_run'];
        if (is_array($lastRun)) {
            $lines[] = sprintf(
                'Last run    : %s — %s%s (%s)',
                substr((string) $lastRun['started_at'], 0, 19),
                (string) $lastRun['outcome'],
                $lastRun['failed_stage'] !== null ? ' @ ' . $lastRun['failed_stage'] : '',
                (string) $lastRun['kind'],
            );
        } else {
            $lines[] = 'Last run    : never recorded';
        }

        $changes = $report['changes'];
        if ($changes !== []) {
            $lines[] = '';
            $lines[] = 'Recent changes:';
            foreach (array_slice($changes, 0, 8) as $change) {
                $lines[] = sprintf(
                    '  %s  %s → %s',
                    (string) $change['package'],
                    (string) ($change['from'] ?? '(none)'),
                    (string) $change['to'],
                );
            }
        }

        $notes = $report['notes'];
        if ($notes !== []) {
            $lines[] = '';
            $lines[] = "What's new:";
            foreach (array_slice($notes, 0, 3) as $note) {
                $lines[] = sprintf('  %s %s', (string) $note['package'], (string) $note['version']);
                foreach (array_slice(explode("\n", (string) $note['body']), 0, 6) as $bodyLine) {
                    $lines[] = '    ' . $bodyLine;
                }
            }
        }

        $lines[] = '';
        $lines[] = 'Full view: say "open updates" for the Updates dialog.';

        return implode("\n", $lines);
    }
}
