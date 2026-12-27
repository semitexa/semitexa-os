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
        $words = OsWords::ofConsole();
        $releases = implode(', ', $report['release_dates']) ?: '—';
        $lines = [
            $words->say('os.replies.updates.updater', ['version' => 'semitexa/update ' . ((string) ($report['updater_version'] ?? '') ?: $words->say('os.replies.updates.workspace'))]),
            $words->say(count($report['release_dates']) > 1 ? 'os.replies.updates.mixed' : 'os.replies.updates.release', ['release' => $releases, 'packages' => $report['packages']]),
        ];

        $lastRun = $report['last_run'];
        if (is_array($lastRun)) {
            $lines[] = $words->say('os.replies.updates.run', [
                'at' => UpdateRunWords::moment($lastRun['started_at'], $words->when(...)),
                'outcome' => UpdateRunWords::outcome($lastRun, $words),
                'kind' => UpdateRunWords::kind($lastRun, $words),
            ]);
        } else {
            $lines[] = $words->say('os.replies.updates.no-run');
        }

        $changes = $report['changes'];
        if ($changes !== []) {
            $lines[] = '';
            $lines[] = $words->say('os.replies.updates.changes');
            foreach (array_slice($changes, 0, 8) as $change) {
                $lines[] = sprintf(
                    '  %s  %s → %s',
                    (string) $change['package'],
                    (string) ($change['from'] ?? '—'),
                    (string) $change['to'],
                );
            }
        }

        $notes = $report['notes'];
        if ($notes !== []) {
            $lines[] = '';
            $lines[] = $words->say('os.replies.updates.notes');
            foreach (array_slice($notes, 0, 3) as $note) {
                $lines[] = sprintf('  %s %s', (string) $note['package'], (string) $note['version']);
                foreach (array_slice(explode("\n", (string) $note['body']), 0, 6) as $bodyLine) {
                    $lines[] = '    ' . $bodyLine;
                }
            }
        }

        $lines[] = '';
        $lines[] = $words->say('os.replies.updates.window');

        return implode("\n", $lines);
    }
}
