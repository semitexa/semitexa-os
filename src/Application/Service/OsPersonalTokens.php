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
use Semitexa\Core\Environment;
use Semitexa\Os\Domain\Exception\TokenRefusedException;
use Semitexa\Platform\User\Application\Service\ActingAsUser;
use Semitexa\Platform\User\Domain\Contract\PlatformUserRepositoryInterface;
use Semitexa\Platform\User\Domain\Exception\ActRefusedException;
use Semitexa\Platform\User\Domain\Model\PlatformUser;
use Semitexa\Platform\User\Domain\Model\UserAct;

/**
 * An account's personal access tokens, as its Settings shows and changes them
 * (tk-osbase-mcp-acts-as-member). Only ever the signed-in account's own: listing reads by owner,
 * revoking checks the owner, issuing names the account and its site.
 *
 * Offered only on a site that has the MCP endpoint: a token opens nothing else, so without it
 * Settings shows no tokens section.
 */
#[AsService]
class OsPersonalTokens
{
    /** `off`: Settings makes no tokens here, for a site that gives them out some other way. */
    public const string IN_SETTINGS = 'SEMITEXA_OS_ACCESS_TOKENS';

    /** Live tokens an account may hold at once. */
    public const int LIVE_MAX = 20;

    /** The latest agents' acts read at once; an older live one is read by itself. */
    private const int ACTS_READ = 100;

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

    /** The acts an owner's agents have; absent where the service is built by hand. */
    #[InjectAsReadonly]
    protected ActingAsUser $acts;

    /** Unset where the service is built by hand (tests): nothing is asked again then. */
    #[InjectAsReadonly]
    protected PlatformUserRepositoryInterface $users;

    /** Set by a test: whether the MCP endpoint counts as installed. */
    protected ?bool $endpointInstalled = null;

    /** Whether Settings makes tokens; the site's own code makes and revokes them here either way. */
    public static function areMadeInSettings(): bool
    {
        return !in_array(strtolower(trim((string) Environment::getEnvValue(self::IN_SETTINGS, 'on'))), ['off', '0', 'false', 'no'], true);
    }

    /**
     * Whether new tokens are offered: to an account of a site that answers at /mcp (an Owner
     * belongs to no one site, and a token acts on one; Fable review, os#61).
     */
    public function offered(?PlatformUser $user = null): bool
    {
        return $user?->getTenantId() !== '' && $this->offeredOn($user?->getTenantId());
    }

    /** Whether a site has them for the accounts of its own; with none named, whether they are there at all. */
    public function offeredOn(?string $tenantId): bool
    {
        return $this->store() !== null
            && isset($this->issuer)
            && ($this->endpointInstalled ?? self::hasEndpoint($tenantId));
    }

    /** The endpoint may be installed and on some of the app's sites only (MCP_ENDPOINT). */
    private static function hasEndpoint(?string $tenantId): bool
    {
        if (!class_exists(self::MCP_ENDPOINT)) {
            return false;
        }
        /** @var array{string, string} $ask a semitexa/mcp from before it could be asked has no such method: there, installed is all there is to know */
        $ask = [self::MCP_ENDPOINT, 'isServedOn'];

        return $tenantId === null || !is_callable($ask) || $ask($tenantId) === true;
    }

    /** Whether it lets anybody in as this account: neither revoked nor over, nor from before the account ended them all. */
    public static function works(PlatformUser $user, MachineCredential $token): bool
    {
        return $token->isActive() && OsAccountAccess::counts($user, $token->getCreatedAt());
    }

    /**
     * The account's own; an owner acting as the user sees and holds only those of their own agents.
     *
     * @return list<MachineCredential> newest first, revoked ones included
     */
    public function of(PlatformUser $user, ?UserAct $act = null): array
    {
        if ($act === null) {
            return array_values(array_filter($this->store()?->findOwnedBy($user->getId()) ?? [], static fn (MachineCredential $c): bool => $c->getActId() === null));
        }

        return array_column(array_filter($this->agents($user), static fn (array $a): bool => $a['act']->actorId === $act->actorId), 'token');
    }

    /**
     * The agents owners let work as this user, the newest first, ended ones included.
     *
     * @return list<array{act: UserAct, token: MachineCredential}>
     */
    public function agents(PlatformUser $user): array
    {
        $tokens = array_filter($this->store()?->findOwnedBy($user->getId()) ?? [], static fn (MachineCredential $c): bool => $c->getActId() !== null);
        if ($tokens === [] || !isset($this->acts)) {
            return [];
        }
        $acts = array_column($this->acts->acts($user->getId(), self::ACTS_READ, forAgents: true), null, 'id');
        $agents = [];
        foreach ($tokens as $token) {
            $id = (string) $token->getActId();
            // One that still works is never left out, however many came after it: it has to be revocable.
            $act = $acts[$id] ?? (self::works($user, $token) ? $this->acts->checkId($id, new \DateTimeImmutable())->act : null);
            if ($act !== null) {
                $agents[] = ['act' => $act, 'token' => $token];
            }
        }

        return $agents;
    }

    /**
     * Not within a transaction of the caller's: the token has to be stored for good before the account is asked about
     * again, or a reset that ends all of the account's tokens meanwhile does not find it.
     *
     * @param PlatformUser $user as read when this request was let in: one read anew has the password's new version, and the token stands
     * @param int|null $days how long it works, one of ActingAsUser::AGENT_DAYS; null: the account's own has no end, an owner's agent the first of them
     * @throws TokenRefusedException with the words the person reads, when it cannot be issued
     */
    public function issue(PlatformUser $user, string $name, ?UserAct $act = null, ?int $days = null): IssuedMachineCredential
    {
        if (!$this->offered($user)) {
            throw new TokenRefusedException(OsWords::ofConsole()->say('os.settings.refused.no-tokens-on-site'));
        }
        if ($days !== null && !in_array($days, ActingAsUser::AGENT_DAYS, true)) {
            throw new TokenRefusedException(OsWords::ofConsole()->say('os.settings.refused.token-days', ['days' => implode(', ', ActingAsUser::AGENT_DAYS)]));
        }
        $live = count(array_filter($this->of($user, $act), static fn (MachineCredential $c): bool => self::works($user, $c)));
        if ($live >= self::LIVE_MAX) {
            throw new TokenRefusedException(OsWords::ofConsole()->say('os.settings.refused.too-many-tokens', ['max' => self::LIVE_MAX]));
        }
        try {
            $issued = $act !== null
                ? $this->issueForAgent($user, $name, $act, $days ?? ActingAsUser::AGENT_DAYS[0])
                : $this->issuer->issueForAccount($user->getId(), $user->getTenantId(), $name, $days === null ? null : new \DateTimeImmutable('+' . $days . ' days'));
        } catch (ActRefusedException $e) {
            throw new TokenRefusedException(OsWords::ofConsole()->why($e->why, $e->params), 0, $e);
        } catch (\InvalidArgumentException $e) {
            throw new TokenRefusedException($e->getMessage(), 0, $e);
        }
        $still = false;
        try {
            $still = $this->isStill($user);
        } finally {
            // Also when that could not be read: the token is shown to nobody then, and would stand among the live ones.
            if (!$still) {
                $id = $issued->credential->getId();
                $act !== null ? $this->revokeAgent($user, $id) : $this->issuer->revokeForAccount($id, $user->getId());
            }
        }
        if (!$still) {
            throw new TokenRefusedException(OsWords::ofConsole()->say('os.settings.refused.password-changed-meanwhile'));
        }

        return $issued;
    }

    /**
     * Whether the account is as $user, read when this request was let in, has it: a new password and a switch-off raise
     * its credential version. Asked once something that acts as the account is stored. A reset and a switch-off change the
     * account first and end all that is stored then, once: what was stored too late for that finds the account changed
     * here. So it has to be stored for good by then, which is not so within a transaction of the caller's. A deletion may
     * not be seen here yet; an account that is gone is refused at each use of the token.
     */
    public function isStill(PlatformUser $user): bool
    {
        if (!isset($this->users)) {
            return true;
        }

        return $this->users->findById($user->getId())?->getCredentialVersion() === $user->getCredentialVersion();
    }

    /** The agent's act is its own: the owner leaves the user's account and the agent goes on. */
    private function issueForAgent(PlatformUser $user, string $name, UserAct $act, int $days): IssuedMachineCredential
    {
        $agent = $this->acts->startForAgent($act, $name, $days, new \DateTimeImmutable());
        try {
            return $this->issuer->issueForAct($agent->id, $user->getId(), $user->getTenantId(), $name, $agent->endsAt);
        } catch (\Throwable $e) {
            $this->acts->end($agent->id, ActingAsUser::ENDED_REVOKED, new \DateTimeImmutable());

            throw $e;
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
        if ($act !== null) {
            return in_array($id, array_map(static fn (MachineCredential $c): string => $c->getId(), $this->of($user, $act)), true) && $this->revokeAgent($user, $id);
        }

        return $this->store() !== null && isset($this->issuer) && $this->issuer->revokeForAccount($id, $user->getId()) !== null;
    }

    /** Take an agent's token back, whichever owner gave it. The act ends first: that alone stops the token. */
    public function revokeAgent(PlatformUser $user, string $id): bool
    {
        // Not by the list of agents: it leaves out an act that is over, and one ended while its token could not be revoked has to be finished.
        foreach ($this->store()?->findOwnedBy($user->getId()) ?? [] as $token) {
            $act = $token->getActId();
            if ($act === null || $token->getId() !== $id || !isset($this->acts)) {
                continue;
            }
            $this->acts->end($act, ActingAsUser::ENDED_REVOKED, new \DateTimeImmutable());

            return isset($this->issuer) && $this->issuer->revokeForAccount($id, $user->getId()) !== null;
        }

        return false;
    }
}
