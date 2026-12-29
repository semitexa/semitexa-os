<?php

declare(strict_types=1);

namespace Semitexa\Os\Tests\Unit\Service;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Auth\Context\AuthContextStore;
use Semitexa\Core\Auth\AuthResult;
use Semitexa\Core\Auth\AuthenticatableInterface;
use Semitexa\Core\Event\EventDispatcherInterface;
use Semitexa\Orm\Domain\Model\ConnectionConfig;
use Semitexa\Orm\OrmManager;
use Semitexa\Os\Application\Service\ProcessRegistry;
use Semitexa\Os\Auth\OsDesktopPrincipal;
use Semitexa\Os\Domain\Model\Process;

/**
 * tk-os-finished-process-marked-stalled. The list marks a process that went silent as stalled, and wrote back the
 * whole row it had read: one that finished in between was stalled again, its result and its time gone. A late
 * progress report did the same.
 */
final class AProcessKeepsItsEndTest extends TestCase
{
    private ?AuthenticatableInterface $user = null;

    private ?AuthResult $result = null;

    private OrmManager $orm;

    private ProcessRegistry $registry;

    /** Runs once, after the first write from now on: what another request did meanwhile. */
    private ?\Closure $meanwhile = null;

    protected function setUp(): void
    {
        [$this->user, $this->result] = [AuthContextStore::getUser(), AuthContextStore::getResult()];
        AuthContextStore::setUser(new OsDesktopPrincipal());
        $events = $this->createStub(EventDispatcherInterface::class);
        $events->method('dispatch')->willReturnCallback(function (): void {
            [$meanwhile, $this->meanwhile] = [$this->meanwhile, null];
            $meanwhile === null || $meanwhile();
        });
        $this->orm = new OrmManager(config: new ConnectionConfig(driver: 'sqlite', sqliteMemory: true), events: $events);
        $this->orm->getAdapter()->execute(
            'CREATE TABLE os_process (
                id TEXT PRIMARY KEY, tenant_id TEXT, source TEXT NOT NULL, origin TEXT NOT NULL, title TEXT NOT NULL,
                status TEXT NOT NULL, started_at TEXT NOT NULL, updated_at TEXT NOT NULL, progress INTEGER,
                detail TEXT, completed_at TEXT, started_by TEXT
            )',
        );
        $this->registry = new ProcessRegistry();
        (new \ReflectionProperty(ProcessRegistry::class, 'orm'))->setValue($this->registry, $this->orm);
    }

    protected function tearDown(): void
    {
        AuthContextStore::clear();
        $this->result === null || AuthContextStore::setResult($this->result);
        $this->user === null || AuthContextStore::setUser($this->user);
    }

    /** @return iterable<string, array{\Closure(ProcessRegistry): mixed, array{string, ?int, ?string}|null}> what another request does with it, and what the list then says */
    public static function meanwhile(): iterable
    {
        yield 'it finished' => [static fn (ProcessRegistry $r): mixed => $r->complete('export', '12 files'), ['done', 100, '12 files']];
        yield 'it failed' => [static fn (ProcessRegistry $r): mixed => $r->fail('export', 'no room'), ['failed', null, 'no room']];
        yield 'it reported' => [static fn (ProcessRegistry $r): mixed => $r->progress('export', 70, 'file 9'), ['running', 70, 'file 9']];
        yield 'it began again' => [static fn (ProcessRegistry $r): mixed => $r->begin('export', 'files', 'Export', progress: 1), ['running', 1, null]];
        yield 'nothing' => [static fn (ProcessRegistry $r): mixed => null, ['stalled', 40, 'file 5']];
    }

    /**
     * @param \Closure(ProcessRegistry): mixed $does
     * @param array{string, ?int, ?string} $listed
     */
    #[Test]
    #[DataProvider('meanwhile')]
    public function what_a_process_did_after_the_list_was_read_is_listed_and_kept(\Closure $does, array $listed): void
    {
        $this->twoSilentOnes();
        // Marking the newer one is a write, and the older one is read by then.
        $this->meanwhile = fn (): mixed => $does($this->registry);

        $rows = $this->registry->all();

        $exportComes = $listed[0] === 'running' ? 0 : 1; // the one that reported last is the first of the live ones
        self::assertSame($exportComes === 0 ? ['Export', 'Import'] : ['Import', 'Export'], self::titles($rows));
        self::assertSame('stalled', $rows[1 - $exportComes]->getStatus());
        self::assertSame($listed, self::told($rows[$exportComes]));
        self::assertSame($listed, self::told($this->registry->find('export')), 'and so it stays in the table');
        self::assertSame(in_array($listed[0], ['done', 'failed'], true), $rows[$exportComes]->getCompletedAt() !== null);
    }

    #[Test]
    public function one_that_was_deleted_after_the_list_was_read_is_not_listed(): void
    {
        $this->twoSilentOnes();
        $this->meanwhile = fn (): mixed => $this->orm->getAdapter()->execute("DELETE FROM os_process WHERE title = 'Export'");

        self::assertSame(['Import'], self::titles($this->registry->all()));
    }

    /** Its place among the rows was that of a running one. */
    #[Test]
    public function one_that_ended_after_the_list_was_read_comes_after_every_live_one(): void
    {
        $this->twoSilentOnes();
        $this->registry->begin('backup', 'files', 'Backup');
        $this->orm->getAdapter()->execute("UPDATE os_process SET updated_at = '2026-01-01 00:00:00' WHERE title = 'Backup'");
        $this->meanwhile = fn (): mixed => $this->registry->complete('export');

        self::assertSame(['Import', 'Backup', 'Export'], self::titles($this->registry->all()));
    }

    /** @return iterable<string, array{\Closure(ProcessRegistry, string): ?Process}> */
    public static function lateReports(): iterable
    {
        yield 'progress' => [static fn (ProcessRegistry $r, string $id): ?Process => $r->progress($id, 90, 'file 11')];
        yield 'heartbeat' => [static fn (ProcessRegistry $r, string $id): ?Process => $r->heartbeat($id)];
    }

    /** @param \Closure(ProcessRegistry, string): ?Process $late */
    #[Test]
    #[DataProvider('lateReports')]
    public function a_late_report_changes_nothing_of_a_process_that_ended(\Closure $late): void
    {
        $this->registry->begin('export', 'files', 'Export');
        $this->registry->complete('export', '12 files');

        self::assertSame(['done', 100, '12 files'], self::told($late($this->registry, 'export')));
        self::assertSame(['done', 100, '12 files'], self::told($this->registry->find('export')));
    }

    /** @param \Closure(ProcessRegistry, string): ?Process $late */
    #[Test]
    #[DataProvider('lateReports')]
    public function a_silent_one_that_reports_is_running_again(\Closure $late): void
    {
        $this->twoSilentOnes();
        $this->registry->all();
        self::assertSame(['stalled', 40, 'file 5'], self::told($this->registry->find('export')));

        self::assertSame('running', $late($this->registry, 'export')?->getStatus());
        self::assertSame('running', $this->registry->find('export')?->getStatus());
    }

    /**
     * @param list<Process> $rows
     * @return list<string>
     */
    private static function titles(array $rows): array
    {
        return array_map(static fn (Process $p): string => $p->getTitle(), $rows);
    }

    private function twoSilentOnes(): void
    {
        $this->registry->begin('export', 'files', 'Export', progress: 40, detail: 'file 5');
        $this->registry->begin('import', 'files', 'Import');
        foreach (['Export' => '-120 seconds', 'Import' => '-60 seconds'] as $title => $ago) {
            $this->orm->getAdapter()->execute('UPDATE os_process SET updated_at = :at WHERE title = :title', [
                'at' => (new \DateTimeImmutable($ago, new \DateTimeZone('UTC')))->format('Y-m-d H:i:s'),
                'title' => $title,
            ]);
        }
    }

    /** @return array{string, ?int, ?string}|null */
    private static function told(?Process $p): ?array
    {
        return $p === null ? null : [$p->getStatus(), $p->getProgress(), $p->getDetail()];
    }
}
