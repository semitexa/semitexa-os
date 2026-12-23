<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Handler\PayloadHandler;

use Semitexa\Core\Attribute\AsPayloadHandler;
use Semitexa\Core\Contract\TypedHandlerInterface;
use Semitexa\Core\Http\CspNonce;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Os\Application\Payload\Request\UpdatesAppPayload;
use Semitexa\Os\Application\Service\OsAppHead;
use Semitexa\Os\Application\Service\UpdatesReport;

/**
 * Renders the Updates / "What's new" dialog body: installed release set,
 * last update run, release notes for recently applied version changes, and
 * the run history. Standalone theme-aware HTML, same surface contract as
 * {@see SettingsAppHandler} (web-mode iframe or OS-mode native window).
 * Everything is server-rendered read-only — there is nothing to submit.
 */
#[AsPayloadHandler(payload: UpdatesAppPayload::class, resource: ResourceResponse::class)]
final class UpdatesAppHandler implements TypedHandlerInterface
{
    public function handle(UpdatesAppPayload $payload, ResourceResponse $resource): ResourceResponse
    {
        $report = (new UpdatesReport())->build(historyLimit: 12);
        $e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');

        $body = $report['available'] === true
            ? $this->renderReport($report, $e)
            : '<p class="empty">The update system (semitexa/update) is not installed on this OS build.</p>';

        $html = $this->page($body);

        $resource->setContent(CspNonce::stamp($html));
        $resource->setHeader('Content-Type', 'text/html; charset=utf-8');
        return $resource;
    }

    /**
     * @param array<string, mixed> $report
     * @param callable(string): string $e
     */
    private function renderReport(array $report, callable $e): string
    {
        $updater = (string) ($report['updater_version'] ?? '') ?: 'dev workspace';
        $releaseSet = (string) ($report['release_set'] ?? '') ?: 'n/a';
        $packages = (int) $report['packages'];

        $lastRun = 'never recorded';
        if (is_array($report['last_run'])) {
            $run = $report['last_run'];
            $lastRun = sprintf(
                '%s — %s%s (%s)',
                substr((string) $run['started_at'], 0, 19),
                (string) $run['outcome'],
                $run['failed_stage'] !== null ? ' @ ' . (string) $run['failed_stage'] : '',
                (string) $run['kind'],
            );
        }

        $head = '<div class="cards">'
            . '<div class="card"><div class="k">Updater</div><div class="v">' . $e($updater) . '</div></div>'
            . '<div class="card"><div class="k">Release set</div><div class="v">' . $e($releaseSet) . '</div>'
            . '<div class="k2">' . $packages . ' packages</div></div>'
            . '<div class="card"><div class="k">Last update run</div><div class="v">' . $e($lastRun) . '</div></div>'
            . '</div>';

        $notesHtml = '';
        foreach (array_slice((array) $report['notes'], 0, 6) as $note) {
            $notesHtml .= '<div class="note"><div class="note-head">' . $e((string) $note['package'])
                . ' <span class="ver">' . $e((string) $note['version']) . '</span>'
                . ($note['date'] !== null ? ' <span class="date">' . $e((string) $note['date']) . '</span>' : '')
                . '</div><pre>' . $e((string) $note['body']) . '</pre></div>';
        }
        if ($notesHtml === '') {
            $notesHtml = '<p class="empty">No release notes recorded yet — they appear after the first update that changes package versions.</p>';
        }

        $changesHtml = '';
        foreach (array_slice((array) $report['changes'], 0, 12) as $change) {
            $changesHtml .= '<tr><td>' . $e(substr((string) $change['at'], 0, 10)) . '</td>'
                . '<td>' . $e((string) $change['package']) . '</td>'
                . '<td>' . $e((string) ($change['from'] ?? '—')) . ' → ' . $e((string) $change['to']) . '</td></tr>';
        }

        $runsHtml = '';
        foreach ((array) $report['runs'] as $run) {
            $outcome = (string) $run['outcome'];
            $runsHtml .= '<tr><td>' . $e(substr((string) $run['started_at'], 0, 19)) . '</td>'
                . '<td>' . $e((string) $run['kind']) . '</td>'
                . '<td><span class="pill ' . $e($outcome) . '">' . $e($outcome)
                . ($run['failed_stage'] !== null ? ' @ ' . $e((string) $run['failed_stage']) : '') . '</span></td>'
                . '<td>' . (int) $run['deltas'] . '</td>'
                . '<td>' . ($run['duration_ms'] !== null ? (int) $run['duration_ms'] . 'ms' : '—') . '</td></tr>';
        }
        if ($runsHtml === '') {
            $runsHtml = '<tr><td colspan="5" class="empty">No update runs recorded yet.</td></tr>';
        }

        return $head
            . '<h3>What&#8217;s new</h3>' . $notesHtml
            . ($changesHtml !== '' ? '<h3>Version changes</h3><table><thead><tr><th>When</th><th>Package</th><th>Change</th></tr></thead><tbody>' . $changesHtml . '</tbody></table>' : '')
            . '<h3>Update history</h3><table><thead><tr><th>Started (UTC)</th><th>Kind</th><th>Outcome</th><th>Pkg Δ</th><th>Duration</th></tr></thead><tbody>'
            . $runsHtml . '</tbody></table>';
    }

    private function page(string $body): string
    {
        $shell = <<<'HTML'
<!DOCTYPE html>
<html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Updates</title>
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
  <h2>Updates</h2>
  <div class="sub">What changed on this system — release notes and update history.</div>
  __BODY__
</body></html>
HTML;

        // strtr, one pass: the body is release-note content and must not be
        // scanned for the asset placeholder.
        return strtr($shell, [
            '__BODY__' => $body,
            '__APP_HEAD__' => OsAppHead::html(),
        ]);
    }
}
