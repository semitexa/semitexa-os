<?php

declare(strict_types=1);

namespace Semitexa\Os\Tests\Unit\Handler;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Api\Application\Db\MySQL\Repository\OAuthGrantRepository;
use Semitexa\Api\Application\Service\OAuth\OAuthTokens;
use Semitexa\Api\Domain\Model\OAuthGrant;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Core\Session\SessionInterface;
use Semitexa\Orm\Domain\Model\ConnectionConfig;
use Semitexa\Orm\OrmManager;
use Semitexa\Os\Application\Handler\PayloadHandler\AgentEndHandler;
use Semitexa\Os\Application\Handler\PayloadHandler\SettingsAppHandler;
use Semitexa\Os\Application\Payload\Request\AgentEndPayload;
use Semitexa\Os\Application\Payload\Request\SettingsAppPayload;
use Semitexa\Os\Application\Payload\Session\OsAdminSessionSegment;
use Semitexa\Os\Application\Service\OsAdminSession;
use Semitexa\Os\Application\Service\OsConnectedApps;
use Semitexa\Os\Application\Service\OsPreferences;
use Semitexa\Platform\Settings\Domain\Contract\SettingsStoreInterface;
use Semitexa\Platform\User\Domain\Contract\PlatformUserRepositoryInterface;
use Semitexa\Platform\User\Domain\Enum\UserRole;
use Semitexa\Platform\User\Domain\Model\PlatformUser;
use Semitexa\Testing\Traits\BuildsContainerManagedObjects;

/** Settings lists the applications a person let work as them, and ends them: the real repository, on SQLite. */
final class SettingsConnectedAppsTest extends TestCase
{
    use BuildsContainerManagedObjects;

    private const string OLDER = '0193e9a0-0000-7000-8000-000000000001';
    private const string NEWER = '0193e9a0-0000-7000-8000-000000000002';

    private OrmManager $orm;
    private OAuthGrantRepository $grants;
    private OsConnectedApps $apps;
    private OsPreferences $prefs;
    private OsAdminSession $admins;

    protected function setUp(): void
    {
        $this->orm = new OrmManager(config: new ConnectionConfig(driver: 'sqlite', sqliteMemory: true));
        $this->orm->getAdapter()->execute('CREATE TABLE api_oauth_grants (id BLOB PRIMARY KEY, code_hash VARCHAR(64) NOT NULL UNIQUE, refresh_key_hash VARCHAR(64) NOT NULL UNIQUE,
            tenant_id VARCHAR(64) NOT NULL, client_id VARCHAR(36) NOT NULL, client_name VARCHAR(255) NOT NULL, account_id VARCHAR(64) NOT NULL, resource VARCHAR(2000) NOT NULL,
            scope VARCHAR(255) NOT NULL, created_at DATETIME NOT NULL, last_used_at DATETIME NULL, revoked_at DATETIME NULL)');
        $this->grants = $this->createWithDependencies(OAuthGrantRepository::class, ['orm' => $this->orm]);
        $tokens = $this->createWithDependencies(OAuthTokens::class, ['grants' => $this->grants]);
        $this->apps = $this->createWithDependencies(OsConnectedApps::class, ['grants' => $this->grants, 'tokens' => $tokens]);

        $users = new class ([self::account('alice'), self::account('bob'), self::account('carol', issued: true), self::account('dan', endedAt: '2026-12-01 12:00:00')]) implements PlatformUserRepositoryInterface {
            /** @param list<PlatformUser> $all */
            public function __construct(private array $all) {}
            public function update(PlatformUser $user): void {}
            public function save(PlatformUser $user): void {}
            public function findById(string $id): ?PlatformUser
            {
                foreach ($this->all as $user) {
                    if ($user->getId() === $id) {
                        return $user;
                    }
                }

                return null;
            }
            public function findByEmail(string $email, ?string $tenantId = null): ?PlatformUser { return null; }
            public function findAll(?string $tenantId = null, bool $includeDisabled = false): array { return $this->all; }
            public function delete(string $id): void {}
        };
        $this->prefs = $this->createWithDependencies(OsPreferences::class, ['settings' => self::settingsStore()]);
        $this->admins = $this->createWithDependencies(OsAdminSession::class, ['users' => $users, 'preferences' => $this->prefs]);
    }

    protected function tearDown(): void
    {
        $this->orm->shutdown();
    }

    #[Test]
    public function a_connection_is_seen_and_ended_by_its_own_account_only(): void
    {
        $this->connect(self::OLDER, 'alice', 'Claude <Code>', '2026-12-01 10:00:00');
        $this->connect(self::NEWER, 'alice', 'ChatGPT', '2026-12-02 10:00:00', renewed: '2026-12-02 11:00:00');
        $alice = $this->signIn('alice');
        $bob = $this->signIn('bob');

        $html = $this->settings($alice);
        self::assertStringContainsString('Claude &lt;Code&gt;', $html);
        self::assertMatchesRegularExpression('/data-connection="' . self::NEWER . '".*data-connection="' . self::OLDER . '"/s', $html, 'the newest first');
        self::assertStringContainsString('ChatGPT<span class="when">Connected 2 Dec 2026, 10:00 UTC · access renewed 2 Dec 2026, 11:00 UTC</span>', $html);
        self::assertStringContainsString('Claude &lt;Code&gt;<span class="when">Connected 1 Dec 2026, 10:00 UTC</span>', $html, 'no renewal is not "never used": it may be at work now');

        $his = $this->settings($bob);
        self::assertStringContainsString('id="password-form"', $his, 'the page itself rendered');
        self::assertStringNotContainsString('Connected applications', $his);
        self::assertSame(404, $this->end($bob, self::OLDER)->getStatusCode());
        self::assertSame([self::NEWER, self::OLDER], $this->standing('alice'));

        self::assertSame(200, $this->end($alice, self::OLDER)->getStatusCode());
        self::assertSame([self::NEWER], $this->standing('alice'));
        self::assertSame(404, $this->end($alice, self::OLDER)->getStatusCode(), 'it is over already');
        $after = $this->settings($alice);
        self::assertStringContainsString('ChatGPT', $after);
        self::assertStringNotContainsString('Claude &lt;Code&gt;', $after);
    }

    /** tk-os-tokens-ended-by-a-reset-are-counted-and-listed: at a reset it could not be ended, and it lets nobody in since. */
    #[Test]
    public function a_connection_from_before_a_reset_is_not_shown(): void
    {
        $this->connect(self::OLDER, 'dan', 'Claude Code', '2026-12-01 10:00:00');
        $this->connect(self::NEWER, 'dan', 'ChatGPT', '2026-12-02 10:00:00');

        preg_match_all('/data-connection="([^"]+)"/', $this->settings($this->signIn('dan')), $shown);
        self::assertSame([self::NEWER], $shown[1]);
        self::assertSame([self::NEWER, self::OLDER], $this->standing('dan'));
    }

    #[Test]
    public function an_issued_password_and_a_stranger_end_nothing(): void
    {
        $this->connect(self::OLDER, 'carol', 'Claude Code', '2026-12-01 10:00:00');

        self::assertSame(403, $this->end($this->signIn('carol'), self::OLDER)->getStatusCode());
        self::assertSame(401, $this->end(self::session(), self::OLDER)->getStatusCode());
        self::assertSame([self::OLDER], $this->standing('carol'));
    }

    private function connect(string $id, string $account, string $client, string $at, ?string $renewed = null): void
    {
        $this->grants->save(new OAuthGrant($id, hash('sha256', 'code' . $id), hash('sha256', 'key' . $id), 'museum', '0193e9a0-0000-7000-8000-00000000000c', $client, $account, 'https://museum.test/mcp', 'mcp', new \DateTimeImmutable($at), $renewed === null ? null : new \DateTimeImmutable($renewed)));
    }

    /** @return list<string> */
    private function standing(string $account): array
    {
        return array_map(static fn (OAuthGrant $g): string => $g->getId(), $this->grants->findStandingOf($account));
    }

    private function signIn(string $who): SessionInterface
    {
        $session = self::session();
        $this->admins->signIn($session, self::account($who, issued: $who === 'carol'));

        return $session;
    }

    private function end(SessionInterface $session, string $id): ResourceResponse
    {
        $payload = new AgentEndPayload();
        $payload->setId($id);

        return $this->createWithDependencies(AgentEndHandler::class, ['session' => $session, 'admins' => $this->admins, 'apps' => $this->apps])->handle($payload, new ResourceResponse());
    }

    private function settings(SessionInterface $session): string
    {
        $handler = $this->createWithDependencies(SettingsAppHandler::class, ['session' => $session, 'prefs' => $this->prefs, 'admins' => $this->admins, 'connected' => $this->apps]);

        return (string) $handler->handle(new SettingsAppPayload(), new ResourceResponse())->getContent();
    }

    private static function account(string $id, bool $issued = false, ?string $endedAt = null): PlatformUser
    {
        return new PlatformUser(id: $id, email: $id . '@museum.test', passwordHash: 'x', displayName: ucfirst($id), role: UserRole::Member, tenantId: 'museum', passwordIssuedByOperator: $issued, tokensCountFrom: $endedAt === null ? null : new \DateTimeImmutable($endedAt));
    }

    private static function session(): SessionInterface
    {
        return new class (new OsAdminSessionSegment()) implements SessionInterface {
            public function __construct(private OsAdminSessionSegment $segment) {}
            public function getPayload(string $payloadClass): object { return $payloadClass === OsAdminSessionSegment::class ? $this->segment : new $payloadClass(); } // @phpstan-ignore return.type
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

    private static function settingsStore(): SettingsStoreInterface
    {
        return new class implements SettingsStoreInterface {
            /** @var array<string, mixed> */
            private array $values = [];
            public function get(string $moduleKey, string $key): mixed { return $this->values[$key] ?? null; }
            public function set(string $moduleKey, string $key, mixed $value): void { $this->values[$key] = $value; }
            public function getForUser(string $moduleKey, string $key, string $userId): mixed { return $this->get($moduleKey, $key); }
            public function setForUser(string $moduleKey, string $key, mixed $value, string $userId): void { $this->set($moduleKey, $key, $value); }
            public function claim(string $moduleKey, string $key, mixed $expected, mixed $next): bool { return false; }
            /** @return array<string, mixed> */
            public function getAll(string $moduleKey): array { return $this->values; }
            /** @return array<string, mixed> */
            public function getAllForUser(string $moduleKey, string $userId): array { return $this->values; }
            public function remove(string $moduleKey, string $key): void { unset($this->values[$key]); }
            public function removeForUser(string $moduleKey, string $key, string $userId): void { $this->remove($moduleKey, $key); }
            public function has(string $moduleKey, string $key): bool { return isset($this->values[$key]); }
            public function hasForUser(string $moduleKey, string $key, string $userId): bool { return $this->has($moduleKey, $key); }
        };
    }
}
