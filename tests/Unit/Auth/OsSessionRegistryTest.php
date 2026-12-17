<?php

declare(strict_types=1);

namespace Semitexa\Os\Tests\Unit\Auth;

use Semitexa\Platform\User\Application\Service\SecurityJournal;
use Semitexa\Platform\User\Domain\Enum\SecurityEventKind;
use Semitexa\Platform\User\Domain\Model\SecurityEvent;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Core\Session\SessionInterface;
use Semitexa\Orm\Domain\Model\ConnectionConfig;
use Semitexa\Orm\OrmManager;
use Semitexa\Os\Application\Handler\PayloadHandler\PasswordChangeHandler;
use Semitexa\Os\Application\Payload\Request\PasswordChangePayload;
use Semitexa\Os\Application\Payload\Session\OsAdminSessionSegment;
use Semitexa\Os\Application\Service\OsAdminSession;
use Semitexa\Os\Application\Service\OsClientLabel;
use Semitexa\Os\Application\Service\OsPreferences;
use Semitexa\Platform\Settings\Domain\Contract\SettingsStoreInterface;
use Semitexa\Platform\User\Application\Service\PasswordHasher;
use Semitexa\Platform\User\Application\Service\SignInRegistry;
use Semitexa\Platform\User\Domain\Contract\PlatformUserRepositoryInterface;
use Semitexa\Platform\User\Domain\Enum\UserRole;
use Semitexa\Platform\User\Domain\Model\PlatformUser;
use Semitexa\Testing\Traits\BuildsContainerManagedObjects;

/**
 * The console's sessions are rows of the account's sign-in registry (tk-osbase-account-security):
 * every request checks its own row, so a session ended anywhere is over at its next request.
 */
final class OsSessionRegistryTest extends TestCase
{
    use BuildsContainerManagedObjects;

    private const PASSWORD = 'correct-horse-battery';

    private OrmManager $orm;
    private SignInRegistry $registry;
    private PlatformUserRepositoryInterface $users;
    private OsAdminSession $admins;

    private SecurityJournal $journal;

    protected function setUp(): void
    {
        $this->orm = new OrmManager(config: new ConnectionConfig(driver: 'sqlite', sqliteMemory: true));
        $this->orm->getAdapter()->execute(
            'CREATE TABLE platform_user_sign_in (
                handle_hash CHAR(64) PRIMARY KEY, id CHAR(32) NOT NULL UNIQUE, user_id VARCHAR(36) NOT NULL,
                tenant_id VARCHAR(64) NOT NULL, credential_version INT NOT NULL DEFAULT 0,
                started_at DATETIME NOT NULL, last_seen_at DATETIME NOT NULL, client VARCHAR(64) NOT NULL,
                ended_at DATETIME NULL, ended_reason VARCHAR(32) NULL
            )',
        );
        $this->orm->getAdapter()->execute(
            'CREATE TABLE platform_user_security_event (
                id CHAR(32) PRIMARY KEY, user_id VARCHAR(36) NOT NULL, tenant_id VARCHAR(64) NOT NULL,
                kind VARCHAR(32) NOT NULL, at DATETIME NOT NULL, client VARCHAR(64) NOT NULL, detail TEXT NOT NULL
            )',
        );
        $this->journal = new SecurityJournal();
        (new \ReflectionProperty($this->journal, 'orm'))->setValue($this->journal, $this->orm);
        $this->registry = new SignInRegistry();
        (new \ReflectionProperty($this->registry, 'orm'))->setValue($this->registry, $this->orm);
        $this->users = new class (self::user()) implements PlatformUserRepositoryInterface {
            public function __construct(public PlatformUser $user) {}
            public function update(PlatformUser $user): void { $this->user = $user; }
            public function save(PlatformUser $user): void { $this->user = $user; }
            public function findById(string $id): ?PlatformUser { return $this->user->getId() === $id ? $this->user : null; }
            public function findByEmail(string $email, ?string $tenantId = null): PlatformUser { return $this->user; }
            public function findAll(?string $tenantId = null, bool $includeDisabled = false): array { return [$this->user]; }
            public function delete(string $id): void {}
        };
        // OsPreferences over an in-memory store: the greeting seeded at sign-in must not reach
        // the process's default database (review, os#59).
        $prefs = $this->createWithDependencies(OsPreferences::class, ['settings' => new class implements SettingsStoreInterface {
            /** @var array<string, mixed> */
            private array $values = [];
            public function get(string $moduleKey, string $key): mixed { return $this->values[$key] ?? null; }
            public function set(string $moduleKey, string $key, mixed $value): void { $this->values[$key] = $value; }
            public function getForUser(string $moduleKey, string $key, string $userId): mixed { return $this->get($moduleKey, $key); }
            public function setForUser(string $moduleKey, string $key, mixed $value, string $userId): void { $this->set($moduleKey, $key, $value); }
            public function claim(string $moduleKey, string $key, mixed $expected, mixed $next): bool { return false; }
            public function getAll(string $moduleKey): array { return $this->values; }
            public function getAllForUser(string $moduleKey, string $userId): array { return $this->values; }
            public function remove(string $moduleKey, string $key): void { unset($this->values[$key]); }
            public function removeForUser(string $moduleKey, string $key, string $userId): void { $this->remove($moduleKey, $key); }
            public function has(string $moduleKey, string $key): bool { return isset($this->values[$key]); }
            public function hasForUser(string $moduleKey, string $key, string $userId): bool { return $this->has($moduleKey, $key); }
        }]);
        $this->admins = $this->createWithDependencies(OsAdminSession::class, ['users' => $this->users, 'signIns' => $this->registry, 'preferences' => $prefs]);
    }

    protected function tearDown(): void
    {
        $this->orm->shutdown();
    }

    #[Test]
    public function a_sign_in_is_listed_under_its_client_and_signing_out_ends_its_row(): void
    {
        $session = self::session();
        $this->admins->signIn($session, $this->account(), 'Firefox on Linux');

        $handle = $this->admins->signInHandle($session);
        self::assertNotNull($handle);
        $listed = $this->registry->list($this->account(), $handle, 3600, new \DateTimeImmutable());
        self::assertCount(1, $listed);
        self::assertSame('Firefox on Linux', $listed[0]->client);
        self::assertTrue($listed[0]->current);

        // A copy of the cookie taken before signing out still names the row.
        $copy = self::session();
        $copy->getPayload(OsAdminSessionSegment::class)->signIn('u1', null, 0);
        $copy->getPayload(OsAdminSessionSegment::class)->setSignInHandle($handle);
        self::assertSame('u1', $this->admins->current($copy)?->getId());

        $this->admins->signOut($session);

        self::assertNull($this->admins->current($copy), 'the row is ended, so a copy of the session is no session');
        self::assertSame([], $this->registry->list($this->account(), '', 3600, new \DateTimeImmutable()));
    }

    #[Test]
    public function a_session_ended_from_elsewhere_is_signed_out_at_its_next_request(): void
    {
        $mine = $this->signedIn();
        $theirs = $this->signedIn();
        $account = $this->account();
        self::assertSame('u1', $this->admins->current($theirs)?->getId());

        $ended = $this->registry->endOthers('u1', (string) $this->admins->signInHandle($mine), SignInRegistry::ENDED_BY_ACCOUNT, new \DateTimeImmutable());

        self::assertSame(1, $ended);
        self::assertNull($this->admins->current($theirs));
        self::assertFalse($theirs->getPayload(OsAdminSessionSegment::class)->isSignedIn(), 'signed out, not just refused once');
        self::assertSame($account->getId(), $this->admins->current($mine)?->getId());
    }

    #[Test]
    public function a_registry_that_cannot_be_read_refuses_the_request_and_keeps_the_session(): void
    {
        $session = $this->signedIn();
        $this->orm->getAdapter()->execute('DROP TABLE platform_user_sign_in');

        self::assertNull($this->admins->current($session));
        self::assertTrue($session->getPayload(OsAdminSessionSegment::class)->isSignedIn(), 'one database blip signs nobody out');
    }

    #[Test]
    public function a_session_from_before_the_registry_signs_in_once_more(): void
    {
        $legacy = self::session();
        $legacy->getPayload(OsAdminSessionSegment::class)->signIn('u1', null, 0);
        self::assertNull($this->admins->signInHandle($legacy));

        self::assertNull($this->admins->current($legacy));
        self::assertFalse($legacy->getPayload(OsAdminSessionSegment::class)->isSignedIn(), 'signed out, with no row minted for it');
        self::assertSame([], $this->orm->getAdapter()->execute('SELECT id FROM platform_user_sign_in')->fetchAll());
    }

    #[Test]
    public function a_committed_password_whose_session_cannot_be_carried_over_says_so(): void
    {
        $mine = $this->signedIn();
        // Its row is not kept (as when it was ended between current() and the write), and the
        // registry cannot take a new one.
        $this->orm->getAdapter()->execute('CREATE TRIGGER row_not_kept BEFORE UPDATE OF credential_version ON platform_user_sign_in BEGIN SELECT RAISE(IGNORE); END');
        $this->orm->getAdapter()->execute('CREATE TRIGGER no_new_rows BEFORE INSERT ON platform_user_sign_in BEGIN SELECT RAISE(ABORT, \'registry down\'); END');

        $response = $this->changePassword($mine, $this->users);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['ok' => true, 'signInAgain' => true], json_decode((string) $response->getContent(), true));
        self::assertSame(1, $this->account()->getCredentialVersion(), 'the password is changed');
    }

    #[Test]
    public function a_new_password_keeps_the_changing_session_on_its_row_and_ends_the_others(): void
    {
        $mine = $this->signedIn();
        $theirs = $this->signedIn();
        $before = $this->admins->signInHandle($mine);

        self::assertSame(200, $this->changePassword($mine, $this->users)->getStatusCode());

        self::assertSame($before, $this->admins->signInHandle($mine), 'the same sign-in goes on, not a new one');
        self::assertSame('u1', $this->admins->current($mine)?->getId());
        self::assertNull($this->admins->current($theirs));
        $reasons = $this->orm->getAdapter()->execute('SELECT ended_reason FROM platform_user_sign_in WHERE ended_at IS NOT NULL')->fetchAll();
        self::assertSame([['ended_reason' => SignInRegistry::ENDED_PASSWORD]], $reasons);
        // And the account's journal says so (tk-osbase-account-security, scenario 2).
        $changed = array_values(array_filter($this->journal->of('u1'), static fn (SecurityEvent $e): bool => $e->kind === SecurityEventKind::PasswordChanged));
        self::assertCount(1, $changed);
    }

    #[Test]
    public function a_password_write_refused_as_stale_ends_and_moves_no_session(): void
    {
        $mine = $this->signedIn();
        $theirs = $this->signedIn();
        $stale = new class ($this->account()) implements PlatformUserRepositoryInterface {
            public function __construct(public PlatformUser $user) {}
            public function update(PlatformUser $user): void { throw new \Semitexa\Orm\Exception\StaleAggregateException('changed meanwhile'); }
            public function save(PlatformUser $user): void {}
            public function findById(string $id): ?PlatformUser { return $this->user->getId() === $id ? $this->user : null; }
            public function findByEmail(string $email, ?string $tenantId = null): PlatformUser { return $this->user; }
            public function findAll(?string $tenantId = null, bool $includeDisabled = false): array { return [$this->user]; }
            public function delete(string $id): void {}
        };

        self::assertSame(409, $this->changePassword($mine, $stale)->getStatusCode());

        self::assertSame([], $this->orm->getAdapter()->execute('SELECT id FROM platform_user_sign_in WHERE ended_at IS NOT NULL OR credential_version <> 0')->fetchAll());
        self::assertSame('u1', $this->admins->current($theirs)?->getId(), 'the other session is untouched');
    }

    #[Test]
    public function signing_in_again_over_a_session_ends_its_old_row(): void
    {
        $session = $this->signedIn();
        $old = $this->admins->signInHandle($session);

        $this->admins->signIn($session, $this->account(), 'Firefox on Linux');

        self::assertNotSame($old, $this->admins->signInHandle($session));
        self::assertCount(1, $this->registry->list($this->account(), '', 3600, new \DateTimeImmutable()), 'one session, not a phantom beside it');
    }

    #[Test]
    public function the_client_is_named_by_browser_family_and_system_only(): void
    {
        self::assertSame('Firefox on Linux', OsClientLabel::of('Mozilla/5.0 (X11; Linux x86_64; rv:133.0) Gecko/20100101 Firefox/133.0'));
        self::assertSame('Chrome on Windows', OsClientLabel::of('Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36'));
        self::assertSame('Edge on Windows', OsClientLabel::of('Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36 Edg/131.0.0.0'));
        self::assertSame('Safari on iOS', OsClientLabel::of('Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Mobile/15E148 Safari/604.1'));
        self::assertSame('Chrome on Android', OsClientLabel::of('Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Mobile Safari/537.36'));
        self::assertSame('A browser', OsClientLabel::of('curl/8.5.0'));
        self::assertSame('', OsClientLabel::of(null));
    }

    private function changePassword(SessionInterface $session, PlatformUserRepositoryInterface $users): ResourceResponse
    {
        $handler = $this->createWithDependencies(PasswordChangeHandler::class, [
            'admins' => $this->admins,
            'users' => $users,
            'hasher' => new PasswordHasher(),
            'orm' => $this->orm,
            'signIns' => $this->registry,
            'journal' => $this->journal,
        ]);
        (new \ReflectionProperty(PasswordChangeHandler::class, 'session'))->setValue($handler, $session);
        $payload = new PasswordChangePayload();
        $payload->setCurrentPassword(self::PASSWORD);
        $payload->setNewPassword('a-new-long-password');
        $payload->setRepeatPassword('a-new-long-password');

        return $handler->handle($payload, new ResourceResponse());
    }

    private function account(): PlatformUser
    {
        $account = $this->users->findById('u1');
        self::assertNotNull($account);

        return $account;
    }

    private function signedIn(): SessionInterface
    {
        $session = self::session();
        $this->admins->signIn($session, $this->account(), 'Firefox on Linux');

        return $session;
    }

    private static function user(): PlatformUser
    {
        return new PlatformUser(
            id: 'u1',
            email: 'owner@example.test',
            passwordHash: password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]),
            displayName: 'Owner',
            role: UserRole::Admin,
        );
    }

    private static function session(): SessionInterface
    {
        return new class (new OsAdminSessionSegment()) implements SessionInterface {
            public function __construct(private OsAdminSessionSegment $segment) {}
            public function getPayload(string $payloadClass): object { return $this->segment; } // @phpstan-ignore return.type
            public function setPayload(object $payload): void {}
            public function regenerate(): void {}
            public function get(string $key, mixed $default = null): mixed { return $default; }
            public function set(string $key, mixed $value): void {}
            public function has(string $key): bool { return false; }
            public function remove(string $key): void {}
            public function clear(): void {}
            public function getId(): string { return 'sess'; }
            public function flash(string $key, mixed $value): void {}
            public function getFlash(string $key, mixed $default = null): mixed { return $default; }
            public function save(): void {}
        };
    }
}
