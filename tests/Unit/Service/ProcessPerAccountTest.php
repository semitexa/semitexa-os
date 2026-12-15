<?php

declare(strict_types=1);

namespace Semitexa\Os\Tests\Unit\Service;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Auth\Context\AuthContextStore;
use Semitexa\Core\Auth\AuthenticatableInterface;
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

    protected function setUp(): void
    {
        $this->userBefore = AuthContextStore::getUser();
    }

    protected function tearDown(): void
    {
        AuthContextStore::clear();
        if ($this->userBefore !== null) {
            AuthContextStore::setUser($this->userBefore);
        }
    }

    #[Test]
    public function an_editor_and_a_member_see_their_own_processes_and_a_manager_sees_all(): void
    {
        $registry = $this->registry();
        $this->signIn('anna', UserRole::Editor);
        $registry->begin('export:1', 'files-app', 'Anna exports');
        $this->signIn('bohdan', UserRole::Member);
        $registry->begin('export:1', 'files-app', 'Bohdan exports');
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
        $registry->begin('export:1', 'files-app', 'Anna exports');

        $this->signIn('bohdan', UserRole::Editor);
        self::assertNull($registry->find('export:1'), 'another\'s process is missing, not forbidden');
        self::assertNull($registry->progress('export:1', 50));
        self::assertNull($registry->complete('export:1'));
        self::assertNull($registry->fail('export:1'));
        $own = $registry->begin('export:1', 'files-app', 'Bohdan exports');
        self::assertSame('Bohdan exports', $own->getTitle(), 'the same id is his own process, beside hers');
        self::assertSame('bohdan', $own->getStartedBy());

        $this->signIn('anna', UserRole::Editor);
        $mine = $registry->find('export:1');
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

    private OrmManager $orm;

    private function registry(): ProcessRegistry
    {
        $this->orm = new OrmManager(config: new ConnectionConfig(driver: 'sqlite', sqliteMemory: true));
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
