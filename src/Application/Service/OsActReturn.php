<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Service;

use Semitexa\Core\Attribute\AsService;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Session\SessionInterface;

/** Where an owner goes on after acting as a user: their own console, in this session or on the site they came from. */
#[AsService]
final class OsActReturn
{
    #[InjectAsReadonly]
    protected OsAdminSession $admins;

    #[InjectAsReadonly]
    protected OsAuthPolicy $policy;

    #[InjectAsReadonly]
    protected OsSiteAddress $sites;

    /** Ends the act under way in this session; the console's address, or null when nobody acted here. */
    public function leave(SessionInterface $session): ?string
    {
        return $this->admins->stopActing($session) ? $this->console($session) : null;
    }

    /**
     * For a page a person opened: when the act ended by itself (its time, a revocation), lets go of it
     * and answers the console's address. Until such a page every request of the session is nobody's
     * ({@see OsAdminSession::currentPrincipal()}).
     */
    public function afterOver(?SessionInterface $session): ?string
    {
        return $session !== null && $this->admins->forgetOverAct($session) ? $this->console($session) : null;
    }

    private function console(SessionInterface $session): string
    {
        // Their own sign-in is in this session, or in the console they came from.
        $origin = $this->admins->currentHere($session) !== null ? '' : (string) $this->sites->of($this->admins->cameFrom($session));

        return $origin . $this->policy->shellPath();
    }
}
