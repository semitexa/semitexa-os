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
 * committed yet when the report comes. It waits for it, and then finds the process ended. On two connections, each of a
 * pool of its own: read without a lock the process was still running, and the report brought it back.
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
        [$answer, $stored] = self::reportWhile(static fn (ProcessRegistry $r, string $id): ?Process => $r->complete($id, '12 files'), $late);

        self::assertSame([['done', 100, '12 files'], ['done', 100, '12 files']], [self::told($answer), self::told($stored)]);
    }

    /**
     * A report that waited counts from when it was written: with the time it began to wait, the process was stalled
     * that much sooner.
     *
     * @param \Closure(ProcessRegistry, string): ?Process $late
     */
    #[Test]
    #[DataProvider('lateReports')]
    public function the_report_has_the_time_it_was_written_at(\Closure $late): void
    {
        [$answer, , $freed] = self::reportWhile(static fn (ProcessRegistry $r, string $id): ?Process => $r->progress($id, 50), $late);

        self::assertGreaterThanOrEqual($freed, $answer?->getUpdatedAt());
    }

    /**
     * @param \Closure(ProcessRegistry, string): ?Process $first writes, and is committed 0.2 s after $late was asked
     * @param \Closure(ProcessRegistry, string): ?Process $late
     * @return array{?Process, ?Process, \DateTimeImmutable} what $late answered, what is in the table then, and when $first let the row go
     */
    private static function reportWhile(\Closure $first, \Closure $late): array
    {
        /** @var \ArrayObject<int, array{?Process, ?Process, \DateTimeImmutable}> $came */
        $came = new \ArrayObject();
        $failure = null;
        $hooks = Runtime::getHookFlags();
        Runtime::enableCoroutine(SWOOLE_HOOK_ALL);
        try {
            Coroutine\run(static function () use ($first, $late, $came, &$failure): void {
                // A pool of one would hold the report up by itself: it would wait for the connection, not for the row.
                [$orm, $other] = [new OrmManager(), new OrmManager(connectionName: 'reports')];
                $id = 'ends-' . bin2hex(random_bytes(6));
                try {
                    [$registry, $reports] = array_map(self::registry(...), [$orm, $other]);
                    $registry->begin($id, 'files', 'Export');
                    self::assertSame('running', $reports->find($id)?->getStatus(), 'its connection is open');
                    $reported = new Channel(1);
                    $freed = $orm->getTransactionManager()->run(static function () use ($registry, $reports, $id, $first, $late, $reported): \DateTimeImmutable {
                        $first($registry, $id);
                        Coroutine::create(static function () use ($reports, $id, $late, $reported): void {
                            try {
                                $reported->push($late($reports, $id) ?? false);
                            } catch (\Throwable $e) {
                                $reported->push($e);
                            }
                        });
                        Coroutine::sleep(0.2);
                        self::assertTrue($reported->isEmpty(), 'the report waits for the row');

                        return new \DateTimeImmutable();
                    });
                    self::assertInstanceOf(\DateTimeImmutable::class, $freed);
                    $answer = $reported->pop(10);
                    $came[] = [$answer instanceof \Throwable ? throw $answer : self::process($answer), $registry->find($id), $freed];
                } catch (\Throwable $e) {
                    $failure = $e;
                } finally {
                    $orm->getQueryAdapter()->execute('DELETE FROM `os_process` WHERE id LIKE :id', ['id' => '%|' . $id]);
                    $orm->shutdown();
                    $other->shutdown();
                }
            });
        } finally {
            // Hooks left on outside a coroutine break PDO in later tests.
            Runtime::enableCoroutine(0);
            Coroutine::set(['hook_flags' => $hooks ?: SWOOLE_HOOK_ALL]);
        }

        return $came[0] ?? throw $failure ?? new \LogicException('Nothing came.');
    }

    /** What a channel gave: false is the null it cannot carry, and what it gives when its time is up. */
    private static function process(mixed $given): ?Process
    {
        return $given instanceof Process ? $given : null;
    }

    private static function registry(OrmManager $orm): ProcessRegistry
    {
        $registry = new ProcessRegistry();
        (new \ReflectionProperty(ProcessRegistry::class, 'orm'))->setValue($registry, $orm);

        return $registry;
    }

    /** @return array{string, ?int, ?string}|null */
    private static function told(?Process $p): ?array
    {
        return $p === null ? null : [$p->getStatus(), $p->getProgress(), $p->getDetail()];
    }
}
