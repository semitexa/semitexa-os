<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Handler\PayloadHandler;

use Semitexa\Core\Attribute\AsPayloadHandler;
use Semitexa\Core\Attribute\InjectAsMutable;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Contract\TypedHandlerInterface;
use Semitexa\Core\Http\CspNonce;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Core\Queue\QueueInspection;
use Semitexa\Core\Queue\QueueStatsReport;
use Semitexa\Core\Session\SessionInterface;
use Semitexa\Os\Application\Payload\Request\QueuesAppPayload;
use Semitexa\Os\Application\Service\OsAppHead;
use Semitexa\Os\Application\Service\OsSkillScope;
use Semitexa\Os\Application\Service\OsWords;

/**
 * The Queues dialog body: what `queue:stats` and `queue:failed` print, for a
 * person who is not at a terminal. Read-only, like the Updates app: retrying
 * or forgetting a dead letter stays on `queue:retry`. Errors are cut to 200
 * characters and payloads are never shown.
 *
 * What it says is in the language of the console; queues, jobs and their
 * errors are shown as they are named.
 *
 * Operator only (an unrestricted OS scope): the queues are the whole
 * server's, and a tenant's admin would read every tenant's job errors.
 */
#[AsPayloadHandler(payload: QueuesAppPayload::class, resource: ResourceResponse::class)]
final class QueuesAppHandler implements TypedHandlerInterface
{
    private const WINDOW_MINUTES = 15;
    private const DEAD_LETTERS = 5;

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
  .bad{color:var(--os-danger);font-weight:600}
</style>
</head>
<body class="os-app">
  <h2>__TITLE__</h2>
  <div class="sub">%LEAD%</div>
  __BODY__
</body></html>
HTML;

    private const string REPORT = <<<'HTML'
<div class="cards">
    <div class="card"><div class="k">{{window}}</div><div class="v">%WINDOW%</div></div>
    <div class="card"><div class="k">{{counters}}</div><div class="v">%COUNTERS%</div>%COUNTERS_ERROR%</div>
  </div>
  <h3>__TITLE__</h3>
  <div class="wide"><table><thead><tr><th>{{queue}}</th><th class="num">{{done}}</th><th class="num">{{retried}}</th><th class="num">{{dead}}</th><th class="num">{{per-minute}}</th><th class="num">{{wait}}</th><th class="num">{{run}}</th><th class="num">{{waiting}}</th><th class="num">{{oldest}}</th></tr></thead><tbody>%ROWS%</tbody></table></div>
  <h3>{{dead-letters}}</h3>%DEAD_LETTERS%%UNREAD%
HTML;

    private const string DEAD_LETTERS_TABLE = <<<'HTML'
<div class="wide"><table><thead><tr><th>{{failed}}</th><th>{{queue}}</th><th>{{job}}</th><th class="num">{{attempts}}</th><th>{{error}}</th></tr></thead><tbody>%ROWS%</tbody></table></div>
  <p class="empty">%RETRY%</p>
HTML;

    #[InjectAsReadonly]
    protected QueueInspection $inspection;

    #[InjectAsReadonly]
    protected OsSkillScope $scope;

    #[InjectAsMutable]
    protected SessionInterface $session;

    public function handle(QueuesAppPayload $payload, ResourceResponse $resource): ResourceResponse
    {
        $words = OsWords::ofConsole();
        $scope = isset($this->scope) ? $this->scope->forSession(isset($this->session) ? $this->session : null) : null;
        if ($scope === null || !$scope->unrestricted) {
            return $this->page($resource->setStatusCode(403), $words, '<p class="empty">{{refused}}</p>');
        }

        $e = OsWords::escaped(...);
        $cut = static fn (string $v): string => mb_strlen($v) > 200 ? mb_substr($v, 0, 200) . '…' : $v;
        $unread = static fn (string $why): string => '<div class="k2 bad">' . $words->html('os.queues.unread', ['why' => $cut($why)]) . '</div>';
        // Core writes them as its commands print them: "12 ms", ">30 s".
        $units = [' ms' => ' ' . $words->say('os.units.ms'), ' s' => ' ' . $words->say('os.units.s')];
        $took = static fn (?int $avg, int|string|null $p95): string => $e(strtr(QueueStatsReport::ms($avg) . ' · ' . QueueStatsReport::ms($p95), $units));

        $report = QueueStatsReport::build($this->inspection, self::WINDOW_MINUTES);

        $rows = '';
        $countersError = null;
        foreach ($report['queues'] as $q) {
            $countersError ??= $q['counters_error'];
            $rows .= '<tr><td>' . $e($q['transport'] . '/' . $q['queue']) . ($q['error'] !== null ? $unread($q['error']) : '') . '</td>'
                . '<td class="num">' . ($q['processed'] ?? '?') . '</td>'
                . '<td class="num">' . ($q['retried'] ?? '?') . '</td>'
                . '<td class="num' . ($q['dead_lettered'] > 0 ? ' bad' : '') . '">' . ($q['dead_lettered'] ?? '?') . '</td>'
                . '<td class="num">' . $e((string) ($q['per_minute'] ?? '?')) . '</td>'
                . '<td class="num">' . $took($q['wait_ms']['avg'], $q['wait_ms']['p95']) . '</td>'
                . '<td class="num">' . $took($q['run_ms']['avg'], $q['run_ms']['p95']) . '</td>'
                . '<td class="num">' . ($q['waiting'] ?? '?') . '</td>'
                . '<td class="num">' . ($q['oldest_waiting_seconds'] !== null ? $e(strtr($q['oldest_waiting_seconds'] . ' s', $units)) : '') . '</td></tr>';
        }

        // Not for a queue whose transport could not be read above: it would be
        // waited on a second time. (Counters that failed do not count: they
        // live elsewhere.) A read that fails is said, not taken for "nothing
        // failed".
        $unreadable = [];
        foreach ($report['queues'] as $q) {
            if ($q['error'] !== null) {
                $unreadable[$q['transport'] . '/' . $q['queue']] = true;
            }
        }
        $failed = '';
        $notRead = [];
        foreach ($this->inspection->targets() as $target) {
            $name = $target['transport'] . '/' . $target['queue'];
            $inspector = $target['inspector'];
            if ($inspector === null || isset($unreadable[$name])) {
                $notRead[] = $name;
                continue;
            }
            try {
                $letters = $inspector->deadLetters($target['queue'], self::DEAD_LETTERS);
            } catch (\Throwable $ex) {
                $notRead[] = $name . ' (' . $cut($ex->getMessage()) . ')';
                continue;
            }
            foreach ($letters as $letter) {
                $failed .= '<tr><td>' . ($letter->failedAt !== null ? $e($words->when($letter->failedAt)) : '') . '</td>'
                    . '<td>' . $e($target['queue']) . '</td>'
                    . '<td>' . $e($letter->target) . '</td>'
                    . '<td class="num">' . $letter->attempts . '</td>'
                    . '<td>' . $e($cut($letter->error)) . '</td></tr>';
            }
        }

        return $this->page($resource, $words, self::REPORT, [
            '%WINDOW%' => $words->html('os.queues.last', ['minutes' => self::WINDOW_MINUTES]),
            '%COUNTERS%' => $report['store'] === 'off' ? $words->html('os.queues.not-recorded') : $e($report['store']),
            '%COUNTERS_ERROR%' => $countersError !== null ? $unread($countersError) : '',
            '%ROWS%' => $rows !== '' ? $rows : '<tr><td colspan="9" class="empty">' . $words->html('os.queues.none') . '</td></tr>',
            '%DEAD_LETTERS%' => match (true) {
                $failed !== '' => $words->fill(self::DEAD_LETTERS_TABLE, 'os.queues.', [
                    '%ROWS%' => $failed,
                    '%RETRY%' => $words->html('os.queues.retry', markup: ['command' => '<code>bin/semitexa queue:retry</code>']),
                ]),
                $notRead === [] => '<p class="empty">' . $words->html('os.queues.no-dead') . '</p>',
                default => '',
            },
            '%UNREAD%' => $notRead !== [] ? '<p class="empty bad">' . $words->html('os.queues.not-read', ['queues' => implode(', ', $notRead)]) . '</p>' : '',
        ]);
    }

    /**
     * @param string $body this file's own markup; what a queue or an error is called comes in $parts
     * @param array<string, string> $parts markup by the mark of its place
     */
    private function page(ResourceResponse $resource, OsWords $words, string $body, array $parts = []): ResourceResponse
    {
        return $resource
            ->setContent(CspNonce::stamp($words->fill(str_replace('__BODY__', $body, self::PAGE), 'os.queues.', $parts + [
                '__LANG__' => $words->lang(),
                '__TITLE__' => $words->html('os.skills.queues.title'),
                '__APP_HEAD__' => OsAppHead::html(),
                '%LEAD%' => $words->html('os.queues.lead', ['minutes' => self::WINDOW_MINUTES]),
            ])))
            ->setHeader('Content-Type', 'text/html; charset=utf-8');
    }
}
