<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Handler\PayloadHandler;

use Semitexa\Core\Attribute\AsPayloadHandler;
use Semitexa\Core\Contract\TypedHandlerInterface;
use Semitexa\Core\Http\CspNonce;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Os\Application\Payload\Request\UpdatesAppPayload;
use Semitexa\Os\Application\Service\OsAppHead;
use Semitexa\Os\Application\Service\OsWords;
use Semitexa\Os\Application\Service\UpdatesReport;

/**
 * Renders the Updates / "What's new" dialog body: installed release set,
 * last update run, release notes for recently applied version changes, and
 * the run history. Standalone theme-aware HTML, same surface contract as
 * {@see SettingsAppHandler} (web-mode iframe or OS-mode native window).
 * Everything is server-rendered read-only — there is nothing to submit.
 *
 * What it says is in the language of the console. The names of packages and
 * stages stay, and so do the release notes, which their packages write in English.
 *
 * @phpstan-import-type Run from UpdatesReport
 * @phpstan-import-type Report from UpdatesReport
 */
#[AsPayloadHandler(payload: UpdatesAppPayload::class, resource: ResourceResponse::class)]
final class UpdatesAppHandler implements TypedHandlerInterface
{
    private const string PAGE = <<<'HTML'
<!DOCTYPE html>
<html lang="__LANG__"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>__TITLE__</title>
__APP_HEAD__
<style>
  .cards{display:flex;gap:14px;flex-wrap:wrap}
  .card{flex:1 1 180px}
  .k,.k2{font-size:13px;color:var(--os-text-mute)} .k{margin-bottom:6px} .k2{margin-top:4px}
  .v{font-size:18px;color:var(--os-text);font-weight:600;word-break:break-word}
  .pill{display:inline-block;padding:3px 10px;border-radius:999px;font-size:12px;font-weight:600}
  .pill.success{background:color-mix(in srgb,var(--os-ok) 16%,transparent);color:var(--os-ok)}
  .pill.noop{background:rgba(var(--os-line-rgb),.16);color:var(--os-text-3)}
  .pill.failed,.pill.aborted{background:color-mix(in srgb,var(--os-danger) 14%,transparent);color:var(--os-danger)}
  .pill.running{background:rgba(var(--accent-rgb),.15);color:var(--accent)}
  .note{background:var(--os-card);border:1px solid var(--os-hairline);border-radius:14px;padding:16px 18px;margin-bottom:12px}
  .note-head{font-weight:600;color:var(--os-text);margin-bottom:8px}
  .ver{color:var(--accent);font-weight:500}
  .date{color:var(--os-text-mute);font-size:13px;font-weight:400}
  pre{margin:0;white-space:pre-wrap;font:14px/1.6 var(--font-ui);color:var(--os-text-2);max-height:260px;overflow-y:auto}
</style>
</head>
<body class="os-app">
  <h2>__TITLE__</h2>
  <div class="sub">{{lead}}</div>
  <div class="cards">
    <div class="card"><div class="k">{{updater}}</div><div class="v">%UPDATER%</div></div>
    <div class="card"><div class="k">{{release-set}}</div><div class="v">%RELEASES%</div><div class="k2">%PACKAGES%</div></div>
    <div class="card"><div class="k">{{last-run}}</div><div class="v">%LAST_RUN%</div></div>
  </div>
  <h3>{{news}}</h3>%NOTES%
  %CHANGES%
  <h3>{{history}}</h3><div class="wide"><table><thead><tr><th>{{started}}</th><th>{{kind}}</th><th>{{outcome}}</th><th>{{changed}}</th><th>{{duration}}</th></tr></thead><tbody>%RUNS%</tbody></table></div>
</body></html>
HTML;

    private const string CHANGES = '<h3>{{changes}}</h3><div class="wide"><table><thead><tr><th>{{when}}</th><th>{{package}}</th><th>{{change}}</th></tr></thead><tbody>%ROWS%</tbody></table></div>';

    public function handle(UpdatesAppPayload $payload, ResourceResponse $resource): ResourceResponse
    {
        return $resource
            ->setContent(CspNonce::stamp(self::page((new UpdatesReport())->build(historyLimit: 12), OsWords::ofConsole())))
            ->setHeader('Content-Type', 'text/html; charset=utf-8');
    }

    /** @param Report $report */
    public static function page(array $report, OsWords $words): string
    {
        return $words->fill(self::PAGE, 'os.updates.', self::parts($report, $words) + [
            '__LANG__' => $words->lang(),
            '__TITLE__' => $words->html('os.skills.updates.title'),
            '__APP_HEAD__' => OsAppHead::html(),
        ]);
    }

    /**
     * @param Report $report
     * @return array<string, string> markup by the mark of its place in {@see PAGE}
     */
    private static function parts(array $report, OsWords $words): array
    {
        $e = OsWords::escaped(...);

        $notes = '';
        foreach (array_slice($report['notes'], 0, 6) as $note) {
            $notes .= '<div class="note"><div class="note-head">' . $e($note['package'])
                . ' <span class="ver">' . $e($note['version']) . '</span>'
                . ($note['date'] !== null ? ' <span class="date">' . $e($note['date']) . '</span>' : '')
                . '</div><pre lang="en">' . $e($note['body']) . '</pre></div>';
        }

        $changes = '';
        foreach (array_slice($report['changes'], 0, 12) as $change) {
            $changes .= '<tr><td>' . $e(self::said($change['at'], $words->day(...))) . '</td>'
                . '<td>' . $e($change['package']) . '</td>'
                . '<td>' . $e(($change['from'] ?? '—') . ' → ' . $change['to']) . '</td></tr>';
        }

        $runs = '';
        foreach ($report['runs'] as $run) {
            $runs .= '<tr><td>' . $e(self::said($run['started_at'], $words->when(...))) . '</td>'
                . '<td>' . $e(self::kind($run, $words)) . '</td>'
                . '<td><span class="pill ' . $e($run['outcome']) . '">' . $e(self::outcome($run, $words)) . '</span></td>'
                . '<td>' . $run['deltas'] . '</td>'
                . '<td>' . ($run['duration_ms'] !== null ? $e($run['duration_ms'] . ' ' . $words->say('os.units.ms')) : '—') . '</td></tr>';
        }

        $last = $report['last_run'];
        $dates = $report['release_dates'];

        return [
            '%UPDATER%' => $e($report['updater_version'] ?: $words->say('os.updates.workspace')),
            '%RELEASES%' => $e(match (count($dates)) {
                0 => $words->say('os.updates.unknown'),
                1 => $dates[0],
                default => $words->say('os.updates.mixed', ['dates' => implode(', ', $dates)]),
            }),
            '%PACKAGES%' => $words->html('os.updates.packages', ['count' => $report['packages']]),
            '%LAST_RUN%' => $e($last === null
                ? $words->say('os.updates.never')
                : sprintf('%s — %s (%s)', self::said($last['started_at'], $words->when(...)), self::outcome($last, $words), self::kind($last, $words))),
            '%NOTES%' => $notes !== '' ? $notes : '<p class="empty">' . $words->html('os.updates.no-notes') . '</p>',
            '%CHANGES%' => $changes !== '' ? $words->fill(self::CHANGES, 'os.updates.', ['%ROWS%' => $changes]) : '',
            '%RUNS%' => $runs !== '' ? $runs : '<tr><td colspan="5" class="empty">' . $words->html('os.updates.no-runs') . '</td></tr>',
        ];
    }

    /** @param Run $run */
    private static function outcome(array $run, OsWords $words): string
    {
        $outcome = $words->say('os.updates.outcomes.' . $run['outcome'], english: $run['outcome']);

        return $run['failed_stage'] === null ? $outcome : $words->say('os.updates.at-stage', ['outcome' => $outcome, 'stage' => $run['failed_stage']]);
    }

    /** @param Run $run */
    private static function kind(array $run, OsWords $words): string
    {
        return $words->say('os.updates.kinds.' . $run['kind'], english: $run['kind']);
    }

    /**
     * The journal writes "2026-12-24T08:13:00.000000Z". What cannot be read as a moment is shown as it is written.
     *
     * @param \Closure(\DateTimeImmutable): string $say
     */
    private static function said(string $at, \Closure $say): string
    {
        $moment = $at === '' ? false : date_create_immutable($at);

        return $moment === false ? $at : $say($moment);
    }
}
