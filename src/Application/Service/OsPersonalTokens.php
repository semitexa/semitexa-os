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
use Semitexa\Platform\User\Domain\Model\UserAct;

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

    /**
     * Whether new tokens are offered: where MCP is installed, to an account of a site (an
     * Owner belongs to no one site, and a token acts on one; Fable review, os#61).
     */
    public function offered(?PlatformUser $user = null): bool
    {
        return $this->store() !== null
            && isset($this->issuer)
            && ($this->endpointInstalled ?? class_exists(self::MCP_ENDPOINT))
            && ($user === null || $user->getTenantId() !== '');
    }

    /**
     * The account's own; an owner acting as the user sees and holds only the act's.
     *
     * @return list<MachineCredential> newest first, revoked ones included
     */
    public function of(PlatformUser $user, ?UserAct $act = null): array
    {
        return array_values(array_filter(
            $this->store()?->findOwnedBy($user->getId()) ?? [],
            static fn (MachineCredential $c): bool => $c->getActId() === $act?->id,
        ));
    }

    /**
     * @throws \RuntimeException with the words the person reads, when it cannot be issued
     */
    public function issue(PlatformUser $user, string $name, ?UserAct $act = null): IssuedMachineCredential
    {
        if (!$this->offered($user)) {
            throw new \RuntimeException('Access tokens are not available on this site.');
        }
        $live = count(array_filter($this->of($user, $act), static fn (MachineCredential $c): bool => $c->isActive()));
        if ($live >= self::LIVE_MAX) {
            throw new \RuntimeException('You have ' . self::LIVE_MAX . ' live tokens. Revoke one you no longer use first.');
        }
        try {
            return $act === null
                ? $this->issuer->issueForAccount($user->getId(), $user->getTenantId(), $name)
                : $this->issuer->issueForAct($act->id, $user->getId(), $user->getTenantId(), $name, $act->endsAt);
        } catch (\InvalidArgumentException $e) {
            throw new \RuntimeException($e->getMessage(), 0, $e);
        }
    }

    private function store(): ?MachineCredentialOwnerStoreInterface
    {
        return isset($this->store) && $this->store instanceof MachineCredentialOwnerStoreInterface ? $this->store : null;
    }

    /**
     * Whether a token of this account was revoked (again); false for any other id. Not gated on
     * MCP being installed: a token issued before it was removed must still be revocable.
     */
    public function revoke(PlatformUser $user, string $id, ?UserAct $act = null): bool
    {
        if ($act !== null && !in_array($id, array_map(static fn (MachineCredential $c): string => $c->getId(), $this->of($user, $act)), true)) {
            return false;
        }

        return $this->store() !== null && isset($this->issuer) && $this->issuer->revokeForAccount($id, $user->getId()) !== null;
    }
}
