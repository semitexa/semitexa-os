<?php

declare(strict_types=1);

namespace Semitexa\Os\Tests\Unit\Handler;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Api\Application\Db\MySQL\Repository\MachineCredentialRepository;
use Semitexa\Api\Application\Service\Credential\MachineCredentialIssuer;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Core\Session\SessionInterface;
use Semitexa\Orm\Domain\Model\ConnectionConfig;
use Semitexa\Orm\OrmManager;
use Semitexa\Os\Application\Handler\PayloadHandler\SessionEndHandler;
use Semitexa\Os\Application\Handler\PayloadHandler\SettingsAppHandler;
use Semitexa\Os\Application\Handler\PayloadHandler\TokenIssueHandler;
use Semitexa\Os\Application\Handler\PayloadHandler\TokenRevokeHandler;
use Semitexa\Os\Application\Payload\Request\SessionEndPayload;
use Semitexa\Os\Application\Payload\Request\SettingsAppPayload;
use Semitexa\Os\Application\Payload\Request\TokenIssuePayload;
use Semitexa\Os\Application\Payload\Request\TokenRevokePayload;
use Semitexa\Os\Application\Payload\Session\OsAdminSessionSegment;
use Semitexa\Os\Application\Service\OsAdminSession;
use Semitexa\Os\Application\Service\OsPersonalTokens;
use Semitexa\Os\Application\Service\OsPreferences;
use Semitexa\Platform\Settings\Domain\Contract\SettingsStoreInterface;
use Semitexa\Platform\User\Domain\Contract\PlatformUserRepositoryInterface;
use Semitexa\Platform\User\Domain\Enum\UserRole;
use Semitexa\Platform\User\Domain\Model\PlatformUser;
use Semitexa\Testing\Traits\BuildsContainerManagedObjects;

/**
 * A member creates, sees and revokes their own personal access tokens in Settings
 * (tk-osbase-mcp-acts-as-member): the real issuer and repository, on SQLite.
 */
final class SettingsTokensTest extends TestCase
{
    use BuildsContainerManagedObjects;

    private OrmManager $orm;
    private MachineCredentialRepository $store;
    private OsPersonalTokens $tokens;
    private OsPreferences $prefs;
    private OsAdminSession $admins;

    protected function setUp(): void
    {
        $this->orm = new OrmManager(config: new ConnectionConfig(driver: 'sqlite', sqliteMemory: true));
        $this->orm->getAdapter()->execute(
            'CREATE TABLE api_machine_credentials (
                id BLOB PRIMARY KEY, client_name VARCHAR(255) NOT NULL, secret_hash TEXT NOT NULL,
                scopes_json TEXT NOT NULL, tenant_id VARCHAR(64) NULL, created_at DATETIME NOT NULL,
                last_used_at DATETIME NULL, request_count INT NOT NULL DEFAULT 0, rotated_at DATETIME NULL,
                revoked_at DATETIME NULL, expires_at DATETIME NULL, owner_user_id VARCHAR(64) NULL,
                first_used_at DATETIME NULL
            )',
        );
        $this->store = new MachineCredentialRepository();
        (new \ReflectionProperty($this->store, 'orm'))->setValue($this->store, $this->orm);
        $issuer = new MachineCredentialIssuer();
        (new \ReflectionProperty($issuer, 'credentials'))->setValue($issuer, $this->store);
        $this->tokens = $this->createWithDependencies(OsPersonalTokens::class, ['issuer' => $issuer, 'store' => $this->store]);
        (new \ReflectionProperty($this->tokens, 'endpointInstalled'))->setValue($this->tokens, true);

        $users = new class ([self::account('alice'), self::account('bob'), self::account('carol', issued: true), self::owner()]) implements PlatformUserRepositoryInterface {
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
    public function a_member_creates_a_token_seen_once_and_listed_by_name_after(): void
    {
        $alice = $this->signIn('alice');

        $answer = $this->issue($alice, 'Claude Desktop');

        self::assertSame(201, $answer->getStatusCode());
        self::assertSame('no-store', $answer->getHeaders()['Cache-Control'] ?? null);
        $body = json_decode((string) $answer->getContent(), true);
        self::assertIsArray($body);
        self::assertIsString($body['token'] ?? null);
        self::assertStringContainsString(':', $body['token'], 'id:secret, sent as a Bearer token');

        $owned = $this->store->findOwnedBy('alice');
        self::assertCount(1, $owned);
        self::assertSame(['mcp'], $owned[0]->getScopes());
        self::assertSame('museum', $owned[0]->getTenantId());

        $html = $this->settings($alice);
        self::assertStringContainsString('Claude Desktop', $html);
        self::assertStringContainsString('never used', $html);
        self::assertStringContainsString('data-token="' . $owned[0]->getId() . '"', $html);
        $secret = substr($body['token'], strlen($owned[0]->getId()) + 1);
        self::assertNotSame('', $secret);
        self::assertStringNotContainsString($secret, $html, 'the secret is answered once and never rendered');
    }

    #[Test]
    public function a_token_is_revoked_by_its_owner_only(): void
    {
        $alice = $this->signIn('alice');
        $bob = $this->signIn('bob');
        $this->issue($alice, 'cli');
        $id = $this->store->findOwnedBy('alice')[0]->getId();

        self::assertSame(404, $this->revoke($bob, $id)->getStatusCode());
        self::assertFalse($this->store->findOwnedBy('alice')[0]->isRevoked());

        self::assertSame(200, $this->revoke($alice, $id)->getStatusCode());
        self::assertTrue($this->store->findOwnedBy('alice')[0]->isRevoked());
        self::assertStringContainsString('Revoked', $this->settings($alice));
    }

    #[Test]
    public function another_account_s_settings_list_none_of_this_one_s_tokens(): void
    {
        $this->issue($this->signIn('alice'), 'alice laptop agent');
        $html = $this->settings($this->signIn('bob'));

        self::assertStringContainsString('Access tokens', $html);
        self::assertStringNotContainsString('alice laptop agent', $html);
    }

    #[Test]
    public function an_issued_password_creates_no_token_and_live_tokens_are_capped(): void
    {
        self::assertSame(403, $this->issue($this->signIn('carol'), 'cli')->getStatusCode());
        self::assertSame([], $this->store->findOwnedBy('carol'));

        $alice = $this->signIn('alice');
        for ($i = 0; $i < OsPersonalTokens::LIVE_MAX; $i++) {
            self::assertSame(201, $this->issue($alice, 'agent ' . $i)->getStatusCode());
        }
        self::assertSame(422, $this->issue($alice, 'one too many')->getStatusCode());
        self::assertCount(OsPersonalTokens::LIVE_MAX, $this->store->findOwnedBy('alice'));
    }

    #[Test]
    public function without_the_mcp_endpoint_no_token_is_offered_but_one_held_is_still_revocable(): void
    {
        $alice = $this->signIn('alice');
        $bob = $this->signIn('bob');
        $this->issue($alice, 'held before MCP went');
        (new \ReflectionProperty($this->tokens, 'endpointInstalled'))->setValue($this->tokens, false);

        $html = $this->settings($bob);
        self::assertStringContainsString('id="password-form"', $html, 'the page itself rendered');
        self::assertStringNotContainsString('Access tokens', $html);
        self::assertSame(422, $this->issue($bob, 'cli')->getStatusCode());

        $held = $this->settings($alice);
        self::assertStringContainsString('held before MCP went', $held);
        self::assertStringNotContainsString('id="token-form"', $held);
        self::assertSame(200, $this->revoke($alice, $this->store->findOwnedBy('alice')[0]->getId())->getStatusCode());
        self::assertTrue($this->store->findOwnedBy('alice')[0]->isRevoked());
    }

    /** One app answers for several sites, and /mcp may be on one of them (MCP_ENDPOINT). */
    #[Test]
    public function a_site_without_the_endpoint_offers_no_token(): void
    {
        (new \ReflectionProperty($this->tokens, 'endpointInstalled'))->setValue($this->tokens, null);
        $alice = self::account('alice');
        $before = getenv('MCP_ENDPOINT');
        try {
            $offered = [];
            foreach (['on', 'off', 'elsewhere', 'elsewhere,' . $alice->getTenantId()] as $setting) {
                putenv('MCP_ENDPOINT=' . $setting);
                $offered[] = $this->tokens->offered($alice);
            }
        } finally {
            putenv($before === false ? 'MCP_ENDPOINT' : 'MCP_ENDPOINT=' . $before);
        }

        $endpoint = (new \ReflectionClassConstant(OsPersonalTokens::class, 'MCP_ENDPOINT'))->getValue();
        self::assertIsString($endpoint);
        self::assertSame(match (true) {
            // verify:accept-test-change the check taken out asked a service with no store, which offers nothing whatever the endpoint is (review, os#84)
            !class_exists($endpoint) => [false, false, false, false],
            // A semitexa/mcp from before it could be asked: installed is all there is to know.
            !method_exists($endpoint, 'isServedOn') => [true, true, true, true],
            default => [true, false, false, true],
        }, $offered);
    }

    /** Cloud, 23.12: its cabinet gives tokens out in an app of its own (Connector). */
    #[Test]
    public function a_site_can_take_access_tokens_out_of_settings(): void
    {
        $alice = $this->signIn('alice');
        $bob = $this->signIn('bob');
        $this->issue($alice, 'still works');
        $this->issue($alice, 'revoked before');
        foreach ($this->store->findOwnedBy('alice') as $token) {
            if ($token->getClientName() === 'revoked before') {
                $this->revoke($alice, $token->getId());
            }
        }
        $before = getenv(OsPersonalTokens::IN_SETTINGS);
        putenv(OsPersonalTokens::IN_SETTINGS . '=off');
        try {
            $html = $this->settings($bob);
            self::assertStringContainsString('id="password-form"', $html, 'the page itself rendered');
            self::assertStringNotContainsString('Access tokens', $html);
            self::assertStringNotContainsString('/mcp', $html);
            self::assertStringNotContainsString('id="token-form"', $html);
            self::assertSame(403, $this->issue($bob, 'cli')->getStatusCode());
            self::assertSame([], $this->store->findOwnedBy('bob'));

            $held = $this->settings($alice);
            self::assertStringContainsString('still works', $held);
            self::assertStringNotContainsString('revoked before', $held);
            self::assertStringNotContainsString('/mcp', $held);

            // The site's own code goes on.
            $user = self::account('bob');
            self::assertTrue($this->tokens->offered($user));
            $id = $this->tokens->issue($user, 'Connector', days: 7)->credential->getId();
            self::assertCount(1, $this->tokens->of($user));
            self::assertSame(200, $this->revoke($bob, $id)->getStatusCode());
        } finally {
            putenv($before === false ? OsPersonalTokens::IN_SETTINGS : OsPersonalTokens::IN_SETTINGS . '=' . $before);
        }
        self::assertStringContainsString('id="token-form"', $this->settings($bob), 'on by default');
    }

    #[Test]
    public function an_owner_of_no_one_site_is_offered_no_token(): void
    {
        $owner = self::session();
        $this->admins->signIn($owner, self::owner());

        $html = $this->settings($owner);
        self::assertStringContainsString('id="password-form"', $html, 'the page itself rendered');
        self::assertStringNotContainsString('Access tokens', $html);
        self::assertSame(422, $this->issue($owner, 'cli')->getStatusCode());
        self::assertSame([], $this->store->findOwnedBy('olga'));
    }

    #[Test]
    public function an_issued_password_revokes_and_ends_nothing(): void
    {
        $this->issue($this->signIn('alice'), 'cli');
        $carol = $this->signIn('carol');
        $foreign = $this->store->findOwnedBy('alice')[0]->getId();

        self::assertSame(403, $this->revoke($carol, $foreign)->getStatusCode());
        self::assertFalse($this->store->findOwnedBy('alice')[0]->isRevoked());

        $end = $this->createWithDependencies(SessionEndHandler::class, ['admins' => $this->admins]);
        (new \ReflectionProperty($end, 'session'))->setValue($end, $carol);
        $payload = new SessionEndPayload();
        $payload->setOthers(true);
        self::assertSame(403, $end->handle($payload, new ResourceResponse())->getStatusCode());
    }

    private function signIn(string $who): SessionInterface
    {
        $session = self::session();
        $account = self::account($who, issued: $who === 'carol');
        $this->admins->signIn($session, $account);

        return $session;
    }

    private function issue(SessionInterface $session, string $name): ResourceResponse
    {
        $handler = $this->createWithDependencies(TokenIssueHandler::class, ['admins' => $this->admins, 'tokens' => $this->tokens]);
        (new \ReflectionProperty($handler, 'session'))->setValue($handler, $session);
        $payload = new TokenIssuePayload();
        $payload->setName($name);

        return $handler->handle($payload, new ResourceResponse());
    }

    private function revoke(SessionInterface $session, string $id): ResourceResponse
    {
        $handler = $this->createWithDependencies(TokenRevokeHandler::class, ['admins' => $this->admins, 'tokens' => $this->tokens]);
        (new \ReflectionProperty($handler, 'session'))->setValue($handler, $session);
        $payload = new TokenRevokePayload();
        $payload->setId($id);

        return $handler->handle($payload, new ResourceResponse());
    }

    private function settings(SessionInterface $session): string
    {
        $handler = $this->createWithDependencies(SettingsAppHandler::class, ['prefs' => $this->prefs, 'admins' => $this->admins, 'tokens' => $this->tokens]);
        (new \ReflectionProperty($handler, 'session'))->setValue($handler, $session);

        return (string) $handler->handle(new SettingsAppPayload(), new ResourceResponse())->getContent();
    }

    private static function account(string $id, bool $issued = false): PlatformUser
    {
        return new PlatformUser(id: $id, email: $id . '@museum.test', passwordHash: 'x', displayName: ucfirst($id), role: UserRole::Member, tenantId: 'museum', passwordIssuedByOperator: $issued);
    }

    /** An Owner of the console, of no one site. */
    private static function owner(): PlatformUser
    {
        return new PlatformUser(id: 'olga', email: 'olga@console.test', passwordHash: 'x', displayName: 'Olga', role: UserRole::Owner, tenantId: '');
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
