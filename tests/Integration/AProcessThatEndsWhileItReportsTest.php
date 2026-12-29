<?php

declare(strict_types=1);

namespace Semitexa\Os\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Orm\OrmManager;
use Semitexa\Os\Application\Service\ProcessRegistry;
use Semitexa\Os\Domain\Model\Process;
use Swoole\Coroutine;
use Swoole\Coroutine\Channel;
use Swoole\Runtime;

/**
 * An app sends its last report and its end apart, and the server may run them side by side: the end is written and not
 * committed yet when the report comes. It waits for it, and then finds the process ended. On two connections: read
 * without a lock the process was still running, and the report brought it back.
 */
#[RequiresPhpExtension('swoole')]
final class AProcessThatEndsWhileItReportsTest extends TestCase
{
    /** @return iterable<string, array{\Closure(ProcessRegistry, string): ?Process}> */
    public static function lateReports(): iterable
    {
        yield 'progress' => [static fn (ProcessRegistry $r, string $id): ?Process => $r->progress($id, 90, 'file 11')];
        yield 'heartbeat' => [static fn (ProcessRegistry $r, string $id): ?Process => $r->heartbeat($id)];
    }

    /** @param \Closure(ProcessRegistry, string): ?Process $late */
    #[Test]
    #[DataProvider('lateReports')]
    public function the_report_does_not_bring_it_back(\Closure $late): void
    {
        $told = $failure = null;
        $hooks = Runtime::getHookFlags();
        Runtime::enableCoroutine(SWOOLE_HOOK_ALL);
        try {
            Coroutine\run(static function () use ($late, &$told, &$failure): void {
                $orm = new OrmManager();
                $id = 'ends-' . bin2hex(random_bytes(6));
                try {
                    $registry = new ProcessRegistry();
                    (new \ReflectionProperty(ProcessRegistry::class, 'orm'))->setValue($registry, $orm);
                    $registry->begin($id, 'files', 'Export');
                    $reported = new Channel(1);
                    $orm->getTransactionManager()->run(static function () use ($registry, $id, $late, $reported): void {
                        $registry->complete($id, '12 files');
                        Coroutine::create(static function () use ($registry, $id, $late, $reported): void {
                            try {
                                $reported->push([self::told($late($registry, $id))]);
                            } catch (\Throwable $e) {
                                $reported->push($e);
                            }
                        });
                        Coroutine::sleep(0.2);
                    });
                    $answer = $reported->pop(10);
                    $told = $answer instanceof \Throwable ? throw $answer : [$answer, self::told($registry->find($id))];
                } catch (\Throwable $e) {
                    $failure = $e;
                } finally {
                    $orm->getQueryAdapter()->execute('DELETE FROM `os_process` WHERE id LIKE :id', ['id' => '%|' . $id]);
                    $orm->shutdown();
                }
            });
        } finally {
            // Hooks left on outside a coroutine break PDO in later tests.
            Runtime::enableCoroutine(0);
            Coroutine::set(['hook_flags' => $hooks ?: SWOOLE_HOOK_ALL]);
        }

        $failure === null || throw $failure;
        self::assertSame([[['done', 100, '12 files']], ['done', 100, '12 files']], $told);
    }

    /** @return array{string, ?int, ?string}|null */
    private static function told(?Process $p): ?array
    {
        return $p === null ? null : [$p->getStatus(), $p->getProgress(), $p->getDetail()];
    }
}
