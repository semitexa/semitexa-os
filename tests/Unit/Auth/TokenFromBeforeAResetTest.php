<?php

declare(strict_types=1);

namespace Semitexa\Os\Tests\Unit\Auth;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Api\Application\Db\MySQL\Repository\MachineCredentialRepository;
use Semitexa\Api\Application\Service\Credential\MachineCredentialIssuer;
use Semitexa\Api\Auth\MachineAuthHandler;
use Semitexa\Core\Request;
use Semitexa\Core\Tenant\DefaultTenantContext;
use Semitexa\Core\Tenant\Layer\OrganizationValue;
use Semitexa\Core\Tenant\TenantContextStoreInterface;
use Semitexa\Orm\Domain\Model\ConnectionConfig;
use Semitexa\Orm\OrmManager;
use Semitexa\Os\Application\Service\OsAccountAccess;
use Semitexa\Platform\User\Application\Db\MySQL\Repository\PlatformUserRepository;
use Semitexa\Platform\User\Domain\Enum\UserStatus;
use Semitexa\Platform\User\Domain\Model\PlatformUser;
use Semitexa\Testing\Traits\BuildsContainerManagedObjects;

/**
 * A reset ends the tokens of an account by an event. Where nobody got it no token is revoked, and each was let in again:
 * the account is as active as before. Here through the stores of both packages, with nobody told.
 */
final class TokenFromBeforeAResetTest extends TestCase
{
    use BuildsContainerManagedObjects;

    private OrmManager $orm;
    private PlatformUserRepository $users;
    private MachineCredentialRepository $credentials;

    protected function setUp(): void
    {
        $this->orm = new OrmManager(config: new ConnectionConfig(driver: 'sqlite', sqliteMemory: true));
        foreach ([
            'CREATE TABLE platform_user (id BLOB PRIMARY KEY, email VARCHAR(255) NOT NULL, password_hash TEXT NOT NULL, display_name VARCHAR(255) NOT NULL,
                tenant_id VARCHAR(64) NOT NULL, role VARCHAR(32) NOT NULL, status VARCHAR(16) NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NULL,
                last_login_at DATETIME NULL, failed_attempts INT NOT NULL DEFAULT 0, locked_until DATETIME NULL, password_issued_by_operator INT NOT NULL DEFAULT 0,
                credential_version INT NOT NULL DEFAULT 0, row_version INT NOT NULL DEFAULT 0, tokens_count_from DATETIME NULL)',
            'CREATE TABLE api_machine_credentials (id BLOB PRIMARY KEY, client_name VARCHAR(255) NOT NULL, secret_hash TEXT NOT NULL, scopes_json TEXT NOT NULL,
                tenant_id VARCHAR(64) NULL, created_at DATETIME NOT NULL, last_used_at DATETIME NULL, request_count INT NOT NULL DEFAULT 0, rotated_at DATETIME NULL,
                revoked_at DATETIME NULL, expires_at DATETIME NULL, owner_user_id VARCHAR(64) NULL, first_used_at DATETIME NULL, act_id CHAR(32) NULL)',
        ] as $sql) {
            $this->orm->getAdapter()->execute($sql);
        }
        $this->users = $this->createWithDependencies(PlatformUserRepository::class, ['orm' => $this->orm]);
        $this->credentials = $this->createWithDependencies(MachineCredentialRepository::class, ['orm' => $this->orm]);
    }

    #[Test]
    public function what_a_reset_or_a_switch_off_did_not_revoke_is_let_in_no_more(): void
    {
        $this->users->save(new PlatformUser(id: '', email: 'anna@museum.test', passwordHash: 'x', tenantId: 'museum'));
        $token = $this->createWithDependencies(MachineCredentialIssuer::class, ['credentials' => $this->credentials])->issueForAccount($this->anna()->getId(), 'museum', 'claude')->token;
        // Made a minute ago: what comes next is not within its second.
        $this->orm->getAdapter()->execute('UPDATE api_machine_credentials SET created_at = :at', ['at' => (new \DateTimeImmutable('-1 minute'))->format('Y-m-d H:i:s')]);
        self::assertTrue($this->letsIn($token));

        $this->users->update($this->anna()->withPasswordHash('changed by its holder'));
        self::assertTrue($this->letsIn($token), 'the tokens stay with a password its holder changed');

        $this->users->update($this->anna()->withPasswordHash('reset', endsTokens: true));
        self::assertFalse($this->letsIn($token));

        $new = $this->createWithDependencies(MachineCredentialIssuer::class, ['credentials' => $this->credentials])->issueForAccount($this->anna()->getId(), 'museum', 'claude')->token;
        self::assertTrue($this->letsIn($new), 'one made right after it works');
        $this->orm->getAdapter()->execute('UPDATE api_machine_credentials SET created_at = :at', ['at' => (new \DateTimeImmutable('-1 minute'))->format('Y-m-d H:i:s')]);
        $this->orm->getAdapter()->execute('UPDATE platform_user SET tokens_count_from = NULL');
        self::assertTrue($this->letsIn($new));
        $this->users->update($this->anna()->withStatus(UserStatus::Disabled)->withStatus(UserStatus::Active));
        self::assertFalse($this->letsIn($new), 'switched off and let in again');
    }

    private function anna(): PlatformUser
    {
        return $this->users->findByEmail('anna@museum.test', 'museum') ?? self::fail('no account');
    }

    private function letsIn(string $token): bool
    {
        $site = new DefaultTenantContext();
        $site->setLayers(new OrganizationValue('museum'));
        $tenants = $this->createStub(TenantContextStoreInterface::class);
        $tenants->method('tryGet')->willReturn($site);
        $handler = new MachineAuthHandler();
        foreach (['credentials' => $this->credentials, 'tenantContextStore' => $tenants, 'accounts' => $this->createWithDependencies(OsAccountAccess::class, ['users' => $this->users])] as $property => $service) {
            (new \ReflectionProperty($handler, $property))->setValue($handler, $service);
        }

        return $handler->handle(new class (new Request('POST', '/mcp', ['Authorization' => 'Bearer ' . $token], [], [], [], [])) {
            public function __construct(private readonly Request $request) {}
            public function getHttpRequest(): Request { return $this->request; }
        })->success ?? self::fail('nobody answered');
    }
}
