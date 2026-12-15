<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Service;

use Semitexa\Auth\Context\AuthContextStore;
use Semitexa\Core\Attribute\AsService;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Session\SessionInterface;
use Semitexa\Assistant\Domain\Model\SkillScope;
use Semitexa\Platform\User\Auth\UserPrincipal;
use Semitexa\Platform\User\Domain\Model\PlatformUser;

/**
 * Turns "who is signed in" into "which skills exist for them".
 *
 * The scope comes from the user row, not from the request: the host, the query
 * string and the session all describe where someone is, while the row is the
 * only place that records what they were granted.
 *
 * An install with the gate switched off (a personal desktop) has no user row to
 * read, and there the operator is the only person at the machine — so the scope
 * is unrestricted. The moment auth is required, an unsigned request gets no
 * scope at all rather than a generous one; callers must treat null as "run
 * nothing".
 */
#[AsService]
final class OsSkillScope
{
    #[InjectAsReadonly]
    protected OsAuthPolicy $policy;

    #[InjectAsReadonly]
    protected OsAdminSession $admins;

    public function forSession(?SessionInterface $session): ?SkillScope
    {
        if (!isset($this->policy) || !$this->policy->isRequired()) {
            return SkillScope::unrestricted();
        }

        // Of this site: another site's admin read their own site's skills
        // here, and an owner's scope is the only one valid on every site.
        return $this->of(isset($this->admins) ? $this->admins->currentHere($session) : null);
    }

    /**
     * The same answer for code that runs inside the request and holds no
     * session: a skill. The person is the one the request was authenticated
     * as, which the console's auth handler read from the same row.
     */
    public function forCurrentRequest(): ?SkillScope
    {
        if (!isset($this->policy) || !$this->policy->isRequired()) {
            return SkillScope::unrestricted();
        }

        $principal = AuthContextStore::getUser();

        return $this->of($principal instanceof UserPrincipal ? $principal->user : null);
    }

    private function of(?PlatformUser $admin): ?SkillScope
    {
        if ($admin === null) {
            return null;
        }

        if ($admin->isOwner()) {
            return SkillScope::unrestricted();
        }

        // A member is scoped to their site like staff; what of the site's
        // skills they are offered is the audience's, asked by
        // OsConsoleAccess::narrow(), which every caller of a restricted scope
        // goes through.
        $tenantId = $admin->getTenantId();

        // An admin bound to no tenant is a misconfiguration, not an operator:
        // only the owner role crosses tenant boundaries, and reading this row
        // as unrestricted would promote a data-entry mistake into full access.
        return $tenantId === '' ? null : SkillScope::forTenant($tenantId);
    }
}
