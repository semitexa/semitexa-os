<?php

declare(strict_types=1);

namespace Semitexa\Os\Tests\Unit\Service;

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
use Semitexa\Platform\User\Auth\UserPrincipal;
use Semitexa\Platform\User\Domain\Enum\UserRole;
use Semitexa\Platform\User\Domain\Model\PlatformUser;

/**
 * Every role sees the processes it started; the site's managers see every one
 * of the tenant's (tk-os-editor-sees-own-processes). A producer id is the
 * reporter's own namespace: nobody reports on, or learns of, another's process
 * by naming its id.
 */
final class ProcessPerAccountTest extends TestCase
{
    private ?AuthenticatableInterface $userBefore = null;

    private ?AuthResult $resultBefore = null;

    protected function setUp(): void
    {
        $this->userBefore = AuthContextStore::getUser();
        $this->resultBefore = AuthContextStore::getResult();
    }

    protected function tearDown(): void
    {
        AuthContextStore::clear();
        if ($this->resultBefore !== null) {
            AuthContextStore::setResult($this->resultBefore);
        }
        if ($this->userBefore !== null) {
            AuthContextStore::setUser($this->userBefore);
        }
    }

    #[Test]
    public function an_editor_and_a_member_see_their_own_processes_and_a_manager_sees_all(): void
    {
        $registry = $this->registry();
        $this->signIn('anna', UserRole::Editor);
        $registry->ofTheReporter()->begin('export:1', 'files-app', 'Anna exports');
        $this->signIn('bohdan', UserRole::Member);
        $registry->ofTheReporter()->begin('export:1', 'files-app', 'Bohdan exports');
        AuthContextStore::setUser(new OsDesktopPrincipal());
        $registry->begin('weave:run', 'weaver', 'Site weaving');

        $this->signIn('anna', UserRole::Editor);
        self::assertSame([['export:1', 'Anna exports']], self::listed($registry));
        $this->signIn('bohdan', UserRole::Member);
        self::assertSame([['export:1', 'Bohdan exports']], self::listed($registry));
        $this->signIn('olena', UserRole::Admin);
        self::assertEqualsCanonicalizing(
            [['export:1', 'Anna exports'], ['export:1', 'Bohdan exports'], ['weave:run', 'Site weaving']],
            self::listed($registry),
        );
        $this->signIn('dmytro', UserRole::Editor);
        self::assertSame([], self::listed($registry), 'an editor who started nothing sees nothing');
    }

    #[Test]
    public function an_id_reaches_only_the_reporters_own_process(): void
    {
        $registry = $this->registry();
        $this->signIn('anna', UserRole::Editor);
        $registry->ofTheReporter()->begin('export:1', 'files-app', 'Anna exports');

        $this->signIn('bohdan', UserRole::Editor);
        $bohdan = $registry->ofTheReporter();
        self::assertNull($bohdan->find('export:1'), 'another\'s process is missing, not forbidden');
        self::assertNull($bohdan->progress('export:1', 50));
        self::assertNull($bohdan->complete('export:1'));
        self::assertNull($bohdan->fail('export:1'));
        $own = $bohdan->begin('export:1', 'files-app', 'Bohdan exports');
        self::assertSame('Bohdan exports', $own->getTitle(), 'the same id is his own process, beside hers');
        self::assertSame('bohdan', $own->getStartedBy());

        $this->signIn('anna', UserRole::Editor);
        $mine = $registry->ofTheReporter()->find('export:1');
        self::assertSame(['Anna exports', 'running', null], [$mine?->getTitle(), $mine?->getStatus(), $mine?->getProgress()]);
        self::assertSame('anna', $mine?->getStartedBy());
    }

    #[Test]
    public function the_site_s_own_process_keeps_its_id_and_belongs_to_no_account(): void
    {
        $registry = $this->registry();
        AuthContextStore::setUser(new OsDesktopPrincipal());
        $p = $registry->begin('tasks:today', 'tasks', 'Today');

        self::assertNull($p->getStartedBy());
        self::assertSame('tasks:today', $registry->toArray($p)['id']);
        self::assertSame(42, $registry->progress('tasks:today', 42)?->getProgress());
    }

    #[Test]
    public function a_process_reported_before_owners_keeps_its_id_and_stays_with_the_managers(): void
    {
        $registry = $this->registry();
        $this->orm->getAdapter()->execute(
            "INSERT INTO os_process (id, tenant_id, source, origin, title, status, started_at, updated_at)
             VALUES ('default|old:1', 'default', 'tasks', 'internal', 'Old', 'done', '2099-01-01 00:00:00', '2099-01-01 00:00:00')",
        );

        $this->signIn('anna', UserRole::Editor);
        self::assertSame([], self::listed($registry));
        $this->signIn('olena', UserRole::Owner);
        self::assertSame([['old:1', 'Old']], self::listed($registry));
    }

    /**
     * A PHP producer is the site's, whoever's request it runs in: a person who
     * ticks a task and the timer write one "Today's plan" (Fable).
     */
    #[Test]
    public function a_php_producer_writes_the_site_s_process_in_anyone_s_request(): void
    {
        $registry = $this->registry();
        $this->signIn('anna', UserRole::Editor);
        $registry->begin('tasks:today', 'tasks', 'Today: 1 of 3');
        AuthContextStore::clear();
        $registry->progress('tasks:today', 66, 'Today: 2 of 3');

        $this->signIn('olena', UserRole::Admin);
        self::assertSame([['tasks:today', 'Today: 1 of 3']], self::listed($registry));
        self::assertSame([66, null], [$registry->all()[0]->getProgress(), $registry->all()[0]->getStartedBy()]);
        $this->signIn('anna', UserRole::Editor);
        self::assertSame([], self::listed($registry), 'the site\'s plan is not hers');
    }

    #[Test]
    public function an_account_holds_a_bounded_number_of_live_processes(): void
    {
        $registry = $this->registry();
        $this->signIn('bohdan', UserRole::Member);
        $bohdan = $registry->ofTheReporter();
        for ($i = 1; $i <= ProcessRegistry::MAX_LIVE_PER_ACCOUNT + 3; $i++) {
            $bohdan->begin('flood:' . $i, 'app', 'Flood ' . $i);
        }
        AuthContextStore::setUser(new OsDesktopPrincipal());
        $registry->begin('weave:run', 'weaver', 'Site weaving');

        $this->signIn('bohdan', UserRole::Member);
        $statuses = array_count_values(array_map(static fn ($p): string => $p->getStatus(), $registry->all()));
        self::assertSame(['running' => ProcessRegistry::MAX_LIVE_PER_ACCOUNT, 'failed' => 3], $statuses);
        AuthContextStore::setUser(new OsDesktopPrincipal());
        self::assertSame('running', $registry->find('weave:run')?->getStatus(), 'the site\'s are not his to push out');

        // Beginning a failed one again is a live process too: the cap holds,
        // and what begin() answers is what storage holds (CodeRabbit, os#46).
        $this->signIn('bohdan', UserRole::Member);
        $again = $bohdan->begin('flood:1', 'app', 'Flood 1 again');
        self::assertSame('running', $again->getStatus());
        self::assertSame('running', $bohdan->find('flood:1')?->getStatus());
        $statuses = array_count_values(array_map(static fn ($p): string => $p->getStatus(), $registry->all()));
        self::assertSame(['running' => ProcessRegistry::MAX_LIVE_PER_ACCOUNT, 'failed' => 3], $statuses);
    }

    /**
     * Members' finished rows pile up, and a list of the newest hundred hid an
     * older live process of the site from its managers
     * (bug-os-processes-list-hides-site-rows-behind-member-rows).
     */
    #[Test]
    public function finished_rows_never_push_a_live_one_out_of_the_list(): void
    {
        $registry = $this->registry();
        AuthContextStore::setUser(new OsDesktopPrincipal());
        $registry->begin('weave:run', 'weaver', 'Site weaving');
        $this->signIn('bohdan', UserRole::Member);
        $bohdan = $registry->ofTheReporter();
        for ($i = 1; $i <= 101; $i++) {
            $bohdan->begin('job:' . $i, 'app', 'Job ' . $i);
            $bohdan->complete('job:' . $i);
        }
        $bohdan->begin('job:failed', 'app', 'Job failed');
        $bohdan->fail('job:failed');
        $bohdan->begin('job:live', 'app', 'Job live');
        // The site's process is the oldest row by far; the members' are newer,
        // each a minute apart (all of them were written in the same second).
        $this->orm->getAdapter()->execute("UPDATE os_process SET updated_at = '2000-01-01 00:00:00' WHERE title = 'Site weaving'");
        for ($i = 1; $i <= 101; $i++) {
            $at = (new \DateTimeImmutable('2020-01-01 00:00:00'))->modify("+{$i} minutes")->format('Y-m-d H:i:s');
            $this->orm->getAdapter()->execute("UPDATE os_process SET updated_at = '{$at}' WHERE title = 'Job {$i}'");
        }

        $this->signIn('olena', UserRole::Admin);
        $listed = $registry->all();
        self::assertCount(100, $listed, 'still bounded');
        // verify:accept-test-change two exact-list assertSame replace four partial checks (contains, not-contains, first item); each list pins more than they did (CodeRabbit os#50)
        // The live ones first, newest first; then the newest finished, a failed
        // one included, in the room left: the oldest finished make the room.
        self::assertSame(
            ['Job live', 'Site weaving', 'Job failed', ...self::jobsDownTo(5)],
            array_map(static fn ($p): string => $p->getTitle(), $listed),
        );

        $this->signIn('bohdan', UserRole::Member);
        self::assertSame(
            ['Job live', 'Job failed', ...self::jobsDownTo(4)],
            array_map(static fn ($p): string => $p->getTitle(), $bohdan->all()),
            'his own only, live first',
        );
    }

    /** @return list<string> 'Job 101', 'Job 100', … down to 'Job $last' */
    private static function jobsDownTo(int $last): array
    {
        return array_map(static fn (int $i): string => 'Job ' . $i, range(101, $last));
    }

    /**
     * The cap read a process as live, then it completed before the cap failed
     * it: it stays done (CodeRabbit, os#46).
     */
    #[Test]
    public function a_process_that_completed_after_the_cap_read_it_stays_done(): void
    {
        $bohdan = $this->twoOverTheCap(meanwhile: static fn (ProcessRegistry $bohdan): mixed => $bohdan->complete('oldest', 'all of it'));

        $bohdan->begin('new', 'app', 'New');

        self::assertNull($this->onWrite, 'it completed between the read and the write');
        $after = $bohdan->find('oldest');
        self::assertNotNull($after);
        self::assertSame('done', $after->getStatus());
        self::assertSame('all of it', $after->getDetail());
    }

    /**
     * The cap read a process, then its producer began it again before the
     * cap's write: that is a new run, and it keeps running
     * (bug-os-process-cap-fails-a-restarted-run, CodeRabbit os#46).
     */
    #[Test]
    public function a_process_begun_again_after_the_cap_read_it_keeps_running(): void
    {
        $bohdan = $this->twoOverTheCap(meanwhile: static fn (ProcessRegistry $bohdan): mixed => $bohdan->begin('oldest', 'app', 'Again'));

        $bohdan->begin('new', 'app', 'New');

        self::assertNull($this->onWrite, 'it began again between the read and the write');
        $after = $bohdan->find('oldest');
        self::assertNotNull($after);
        self::assertSame('running', $after->getStatus());
        self::assertSame('Again', $after->getTitle());
    }

    /** The run the cap read, still live and never restarted, is the one it fails. */
    #[Test]
    public function the_run_the_cap_read_is_failed(): void
    {
        $bohdan = $this->twoOverTheCap();

        $bohdan->begin('new', 'app', 'New');

        foreach (['oldest', 'older'] as $id) {
            $p = $bohdan->find($id);
            self::assertSame(['failed', 'Too many processes at once'], [$p?->getStatus(), $p?->getDetail()]);
            self::assertNotNull($p?->getCompletedAt());
        }
        self::assertSame('running', $bohdan->find('live 1')?->getStatus());
    }

    /**
     * An account that holds as many as it may and two more, as before the cap was there. They are failed one after the
     * other, 'older' first, and $meanwhile runs once that one is.
     *
     * @param (\Closure(ProcessRegistry): mixed)|null $meanwhile
     */
    private function twoOverTheCap(?\Closure $meanwhile = null): ProcessRegistry
    {
        $registry = $this->registry();
        $this->signIn('bohdan', UserRole::Member);
        $bohdan = $registry->ofTheReporter();
        $ids = ['oldest', 'older', ...array_map(static fn (int $n): string => 'live ' . $n, range(1, ProcessRegistry::MAX_LIVE_PER_ACCOUNT - 1))];
        foreach ($ids as $second => $id) {
            $at = sprintf('2099-01-01 00:00:%02d', $second);
            $this->orm->getAdapter()->execute(
                "INSERT INTO os_process (id, tenant_id, started_by, source, origin, title, status, started_at, updated_at)
                 VALUES (:id, 'default', 'bohdan', 'app', 'external', :title, 'running', :began, :at)",
                ['id' => 'default|bohdan|' . $id, 'title' => $id, 'began' => $at, 'at' => $at],
            );
        }
        $this->onWrite = function () use ($bohdan, $meanwhile): void {
            if ($bohdan->find('older')?->getStatus() === 'failed') {
                $this->onWrite = null;
                $meanwhile === null || $meanwhile($bohdan);
            }
        };

        return $bohdan;
    }

    /**
     * A row written before the account joined the key, under a producer id
     * shaped like '<account>|export', sits where that account's 'export'
     * would. It stays the site's (CodeRabbit, os#46).
     */
    #[Test]
    public function a_site_row_under_a_person_s_key_is_not_theirs(): void
    {
        $registry = $this->registry();
        $this->orm->getAdapter()->execute(
            "INSERT INTO os_process (id, tenant_id, source, origin, title, status, started_at, updated_at, started_by)
             VALUES ('default|anna|export', 'default', 'updates', 'internal', 'Site export', 'running', '2026-12-15 10:00:00', '2026-12-15 10:00:00', NULL)",
        );
        $this->signIn('anna', UserRole::Editor);
        $anna = $registry->ofTheReporter();

        self::assertNull($anna->find('export'));
        self::assertNull($anna->progress('export', 50, 'mine now'));
        self::assertNull($anna->heartbeat('export'));
        self::assertNull($anna->complete('export'));
        self::assertNull($anna->fail('export'));
        try {
            $anna->begin('export', 'app', 'Anna exports');
            self::fail('begin() took a row that is not hers');
        } catch (\DomainException) {
        }

        AuthContextStore::setUser(new OsDesktopPrincipal());
        $row = $registry->all()[0];
        self::assertSame(['Site export', null, null], [$row->getTitle(), $row->getProgress(), $row->getDetail()]);
        self::assertContains($row->getStatus(), ['running', 'stalled'], 'not finished by her (stalled: its heartbeat is old)');
    }

    #[Test]
    public function nobody_the_console_knows_sees_nothing(): void
    {
        $registry = $this->registry();
        AuthContextStore::setUser(new OsDesktopPrincipal());
        $registry->begin('weave:run', 'weaver', 'Site weaving');

        AuthContextStore::clear();
        self::assertSame([], $registry->all());
        self::assertCount(1, (function () use ($registry): array {
            AuthContextStore::setUser(new OsDesktopPrincipal());

            return $registry->all();
        })());
    }

    #[Test]
    public function a_manager_sees_whose_process_it_is(): void
    {
        $registry = $this->registry();
        $this->signIn('bohdan', UserRole::Member);
        $p = $registry->ofTheReporter()->begin('updates', 'updates', 'Updating the site');

        self::assertSame('bohdan', $registry->toArray($p)['started_by']);
    }

    private OrmManager $orm;

    /** Runs after every write: what another request did meanwhile. */
    private ?\Closure $onWrite = null;

    private function registry(): ProcessRegistry
    {
        $events = $this->createStub(EventDispatcherInterface::class);
        $events->method('dispatch')->willReturnCallback(function (): void {
            $this->onWrite === null || ($this->onWrite)();
        });
        $this->orm = new OrmManager(config: new ConnectionConfig(driver: 'sqlite', sqliteMemory: true), events: $events);
        $this->orm->getAdapter()->execute(
            'CREATE TABLE os_process (
                id TEXT PRIMARY KEY, tenant_id TEXT, source TEXT NOT NULL, origin TEXT NOT NULL, title TEXT NOT NULL,
                status TEXT NOT NULL, started_at TEXT NOT NULL, updated_at TEXT NOT NULL, progress INTEGER,
                detail TEXT, completed_at TEXT, started_by TEXT
            )',
        );
        $registry = new ProcessRegistry();
        (new \ReflectionProperty(ProcessRegistry::class, 'orm'))->setValue($registry, $this->orm);

        return $registry;
    }

    private function signIn(string $id, UserRole $role): void
    {
        AuthContextStore::setUser(new UserPrincipal(new PlatformUser(id: $id, email: $id . '@example.test', passwordHash: 'x', tenantId: 'default', role: $role)));
    }

    /** @return list<array{0: string, 1: string}> */
    private static function listed(ProcessRegistry $registry): array
    {
        return array_map(
            static fn ($p): array => [$registry->toArray($p)['id'], $p->getTitle()],
            $registry->all(),
        );
    }
}
