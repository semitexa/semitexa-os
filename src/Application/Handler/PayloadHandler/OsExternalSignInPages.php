<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Handler\PayloadHandler;

use Semitexa\Core\Attribute\InjectAsMutable;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Core\Tenant\TenantContextInterface;
use Semitexa\Core\Tenant\TenantContextStoreInterface;
use Semitexa\Os\Application\Service\OsAdminSession;
use Semitexa\Os\Application\Service\OsClientLabel;
use Semitexa\Os\Application\Service\OsExternalSignIn;
use Semitexa\Platform\User\Application\Service\ExternalAccounts;
use Semitexa\Platform\User\Domain\Model\PlatformUser;

/**
 * What the steps of a sign-in through a provider share ({@see OsExternalSignIn}): where each ends. Whose account
 * somebody is, and what has to be proven for it, is {@see ExternalAccounts}' to say.
 */
abstract class OsExternalSignInPages extends OsVisitorForms
{
    /** The flash the page they come back to says once: the rest of a key under `os.login.external.said.`. */
    public const string SAID = 'os.external-sign-in.said';

    /** Mutable: it reads the request's host. */
    #[InjectAsMutable]
    protected OsExternalSignIn $external;

    #[InjectAsReadonly]
    protected ExternalAccounts $accounts;

    #[InjectAsReadonly]
    protected OsAdminSession $admins;

    /** The site the request is for; absent without tenancy. */
    #[InjectAsReadonly(optional: true)]
    protected TenantContextStoreInterface $tenants;

    protected function site(): ?TenantContextInterface
    {
        return isset($this->tenants) ? $this->tenants->tryGet() : null;
    }

    /** Whoever is signed in here as themselves, and may change how: nobody else adds a way in to an account. */
    protected function themselves(): ?PlatformUser
    {
        $principal = $this->admins->principalHere($this->session);

        return $principal === null || $principal->isActedAs() || $principal->user->isPasswordIssuedByOperator() ? null : $principal->user;
    }

    /**
     * Back to where it was begun, which says what came of it: the sign-in page, or the console, where Settings is open.
     *
     * @template T of ResourceResponse
     * @param T $resource
     * @return T
     */
    protected function back(ResourceResponse $resource, string $said, bool $toSettings = false): ResourceResponse
    {
        $this->session->flash(self::SAID, $said);

        return $this->to($resource, $toSettings ? $this->policy->shellPath() : $this->policy->loginPath());
    }

    /**
     * @template T of ResourceResponse
     * @param T $resource
     * @return T
     */
    protected function to(ResourceResponse $resource, string $path): ResourceResponse
    {
        $resource->setHeader('Cache-Control', 'no-store');
        $resource->setRedirect($path);

        return $resource;
    }

    /**
     * Signed in, as with a password: {@see OsLoginSubmitHandler}. $language is what the page they began on spoke.
     *
     * @template T of ResourceResponse
     * @param T $resource
     * @return T
     */
    protected function letIn(ResourceResponse $resource, PlatformUser $user, string $next, string $language): ResourceResponse
    {
        // A listener of the account's making may have kept it out. Its status, not the lock of wrong passwords: whoever
        // knows the address can lock that, and no password was given here.
        if (!$user->getStatus()->canAuthenticate() || !$this->admins->isLetInHere($user)) {
            return $this->back($resource, 'not-let-in');
        }
        $this->admins->signIn($this->session, $user, OsClientLabel::of($this->request->getHeader('User-Agent')), language: $language);
        $intended = $this->admins->takeIntendedPath($this->session);

        return $this->to($resource, match (true) {
            // Something waited for this very account: now they are asked whether to connect it.
            $this->admins->asksToConnect($this->session, $next) => OsExternalSignIn::PATH,
            $user->isPasswordIssuedByOperator() => '/os/app/settings',
            default => $this->policy->safeReturnPath($next !== '' ? $next : $intended),
        });
    }
}
