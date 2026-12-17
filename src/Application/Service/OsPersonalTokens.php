<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Service;

use Semitexa\Api\Application\Service\Credential\IssuedMachineCredential;
use Semitexa\Api\Application\Service\Credential\MachineCredentialIssuer;
use Semitexa\Api\Domain\Contract\MachineCredentialOwnerStoreInterface;
use Semitexa\Api\Domain\Contract\MachineCredentialRepositoryInterface;
use Semitexa\Api\Domain\Model\MachineCredential;
use Semitexa\Core\Attribute\AsService;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Platform\User\Domain\Model\PlatformUser;

/**
 * An account's personal access tokens, as its Settings shows and changes them
 * (tk-osbase-mcp-acts-as-member). Only ever the signed-in account's own: listing reads by owner,
 * revoking checks the owner, issuing names the account and its site.
 *
 * Offered only where the MCP endpoint is installed: a token opens nothing else, so without it
 * Settings shows no tokens section.
 */
#[AsService]
class OsPersonalTokens
{
    /** Live tokens an account may hold at once. */
    public const int LIVE_MAX = 20;

    private const string MCP_ENDPOINT = 'Semitexa\\Mcp\\Application\\Payload\\Request\\McpEndpointPayload';

    /** Unset where the service is built by hand (tests) without one: then no tokens are offered. */
    #[InjectAsReadonly]
    protected MachineCredentialIssuer $issuer;

    /**
     * The credential store; tokens are offered only when it can list by owner
     * (MachineCredentialOwnerStoreInterface, a separate contract so older stores still bind).
     */
    #[InjectAsReadonly]
    protected MachineCredentialRepositoryInterface $store;

    /** Set by a test: whether the MCP endpoint counts as installed. */
    protected ?bool $endpointInstalled = null;

    public function offered(): bool
    {
        return isset($this->issuer, $this->store)
            && $this->store instanceof MachineCredentialOwnerStoreInterface
            && ($this->endpointInstalled ?? class_exists(self::MCP_ENDPOINT));
    }

    /** @return list<MachineCredential> the account's tokens, newest first, revoked ones included */
    public function of(PlatformUser $user): array
    {
        return $this->owners()?->findOwnedBy($user->getId()) ?? [];
    }

    /**
     * @throws \RuntimeException with the words the person reads, when it cannot be issued
     */
    public function issue(PlatformUser $user, string $name): IssuedMachineCredential
    {
        $owners = $this->owners();
        if ($owners === null) {
            throw new \RuntimeException('Access tokens are not available on this site.');
        }
        $live = count(array_filter($owners->findOwnedBy($user->getId()), static fn (MachineCredential $c): bool => $c->isActive()));
        if ($live >= self::LIVE_MAX) {
            throw new \RuntimeException('You have ' . self::LIVE_MAX . ' live tokens. Revoke one you no longer use first.');
        }
        try {
            return $this->issuer->issueForAccount($user->getId(), $user->getTenantId(), $name);
        } catch (\InvalidArgumentException $e) {
            throw new \RuntimeException($e->getMessage(), 0, $e);
        }
    }

    private function owners(): ?MachineCredentialOwnerStoreInterface
    {
        return $this->offered() && $this->store instanceof MachineCredentialOwnerStoreInterface ? $this->store : null;
    }

    /** Whether a token of this account was revoked (again); false for any other id. */
    public function revoke(PlatformUser $user, string $id): bool
    {
        return $this->offered() && $this->issuer->revokeForAccount($id, $user->getId()) !== null;
    }
}
