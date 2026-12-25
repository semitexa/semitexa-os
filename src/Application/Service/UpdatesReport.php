<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Service;

use Semitexa\Core\Support\ProjectRoot;
use Semitexa\Orm\Application\Service\Connection\ConnectionRegistry;
use Semitexa\Update\Application\Service\Changelog\PackageChangelogReader;
use Semitexa\Update\Application\Service\Packaging\Releases\Support\InstalledSemitexaPackageReader;
use Semitexa\Update\Application\Service\RunJournalRepository;
use Semitexa\Update\Application\Service\UpdateRunnerFactory;

/**
 * Read-only aggregation behind the OS "Updates / What's new" surface: current
 * release set, last update run, run history, applied version changes, and
 * their release notes. Data comes from the semitexa/update run journal and
 * per-package CHANGELOG.md files.
 *
 * It holds data, no sentences: the window says it in the language of the
 * console, the skill in the assistant's.
 *
 * @phpstan-type Run array{id: string, started_at: string, kind: string, actor: ?string, outcome: string, failed_stage: ?string, deltas: int, patches: int, duration_ms: ?int}
 * @phpstan-type Change array{at: string, package: string, from: ?string, to: string, outcome: string}
 * @phpstan-type Note array{package: string, version: string, date: ?string, body: string}
 * @phpstan-type Report array{updater_version: ?string, packages: int, release_dates: list<string>, last_run: ?Run, runs: list<Run>, changes: list<Change>, notes: list<Note>}
 */
final class UpdatesReport
{
    /** @return Report */
    public function build(int $historyLimit = 10): array
    {
        $projectRoot = ProjectRoot::get();

        $report = [
            'updater_version' => UpdateRunnerFactory::installedUpdaterVersion(),
            'packages'        => 0,
            'release_dates'   => [], // of the releases the installed packages come from: one, unless they are mixed
            'last_run'        => null,
            'runs'            => [],
            'changes'         => [],
            'notes'           => [],
        ];

        $installed = (new InstalledSemitexaPackageReader())->read($projectRoot);
        $report['packages'] = count($installed);
        if ($installed !== []) {
            $dates = array_values(array_unique(array_map(
                static fn (string $v): string => substr($v, 0, 10),
                $installed,
            )));
            sort($dates);
            $report['release_dates'] = $dates;
        }

        try {
            $adapter = (new ConnectionRegistry())->manager('default')->getAdapter();
            $journal = new RunJournalRepository($adapter);
            $records = $journal->findRecent($historyLimit);
        } catch (\Throwable) {
            $records = [];
        }

        $reader = new PackageChangelogReader($projectRoot);
        $seenDelta = [];
        foreach ($records as $i => $run) {
            $row = [
                'id'           => $run->id,
                'started_at'   => $run->startedAt,
                'kind'         => $run->kind,
                'actor'        => $run->actor,
                'outcome'      => $run->outcome->value,
                'failed_stage' => $run->failedStage,
                'deltas'       => count($run->packageDeltas),
                'patches'      => $run->patchesApplied,
                'duration_ms'  => $run->durationMs,
            ];
            $report['runs'][] = $row;
            if ($i === 0) {
                $report['last_run'] = $row;
            }

            foreach ($run->packageDeltas as $package => $delta) {
                $from = isset($delta['from']) ? (string) $delta['from'] : null;
                $to = (string) ($delta['to'] ?? '?');
                $key = $package . '|' . $from . '|' . $to;
                if (isset($seenDelta[$key])) {
                    continue;
                }
                $seenDelta[$key] = true;

                $report['changes'][] = [
                    'at'      => $run->completedAt ?? $run->startedAt,
                    'package' => (string) $package,
                    'from'    => $from,
                    'to'      => $to,
                    'outcome' => $run->outcome->value,
                ];

                foreach ($reader->notesBetween((string) $package, $from, $to) as $note) {
                    $report['notes'][] = [
                        'package' => $note->package,
                        'version' => $note->version,
                        'date'    => $note->date,
                        'body'    => $note->body,
                    ];
                }
            }
        }

        return $report;
    }
}
