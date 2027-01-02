<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Service;

use Semitexa\Core\Attribute\AsService;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Environment;
use Semitexa\Core\Log\FallbackErrorLogger;
use Semitexa\Core\Exception\ServiceUnavailableException;
use Semitexa\Core\Session\SessionInterface;
use Semitexa\Core\Tenant\TenantContextInterface;
use Semitexa\Core\Tenant\TenantContextStoreInterface;
use Semitexa\Os\Application\Payload\Session\OsActingSegment;
use Semitexa\Os\Application\Payload\Session\OsAgentRequestSegment;
use Semitexa\Os\Application\Payload\Session\OsAdminSessionSegment;
use Semitexa\Os\Application\Payload\Session\OsExternalSignInSegment;
use Semitexa\Platform\Settings\Domain\Contract\PersonalSettingClaimsInterface;
use Semitexa\Platform\User\Application\Service\ActingAsUser;
use Semitexa\Platform\User\Application\Service\ExternalAccounts;
use Semitexa\Platform\User\Application\Service\SignInRegistry;
use Semitexa\Platform\User\Auth\UserPrincipal;
use Semitexa\Platform\User\Domain\Enum\SignInState;
use Semitexa\Platform\User\Domain\Contract\PlatformUserRepositoryInterface;
use Semitexa\Platform\User\Domain\Model\PlatformUser;
use Semitexa\Platform\User\Domain\Service\SiteAccess;

/**
 * The console's own session: who is signed in, and the two acts that change it.
 *
 * Stateless by construction — the caller hands in the session it already holds.
 * A service that cached the resolved admin would have to be execution-scoped,
 * and an execution-scoped service cannot be injected into a handler at all (the
 * container refuses, to stop one frozen instance leaking one request's identity
 * into the next). Reading the row on every call also means a disabled account
 * loses access on its next request rather than at its next sign-in.
 */
#[AsService]
final class OsAdminSession
{
    /** Set only by a test; production builds it lazily. */
    protected ?OsPreferences $preferences = null;

    #[InjectAsReadonly]
    protected PlatformUserRepositoryInterface $users;

    /** The site the request is for; absent without tenancy. */
    #[InjectAsReadonly(optional: true)]
    protected TenantContextStoreInterface $tenants;

    /**
     * The account's sessions (platform_user_sign_in): every request checks this one's row, so a
     * session the account ended elsewhere is gone at its next request. Unset where the service is
     * built by hand (tests): sessions are not registered then.
     */
    #[InjectAsReadonly]
    protected SignInRegistry $signIns;

    /** Owners acting as users. Unset where the service is built by hand (tests): nobody acts then. */
    #[InjectAsReadonly]
    protected ActingAsUser $acts;

    /** Providers' accounts waiting to be connected. Unset where the service is built by hand (tests): none waits then. */
    #[InjectAsReadonly]
    protected ExternalAccounts $external;

    /** Unset where the service is built by hand (tests): no language is kept at a sign-in then. */
    #[InjectAsReadonly]
    protected PersonalSettingClaimsInterface $claims;

    /** The signed-in admin, or the user an owner is acting as here; null when nobody is. */
    public function current(?SessionInterface $session): ?PlatformUser
    {
        return $this->currentPrincipal($session)?->user;
    }

    /** {@see current()} with the act, when an owner is acting as the user. */
    public function currentPrincipal(?SessionInterface $session): ?UserPrincipal
    {
        if ($session === null) {
            return null;
        }
        $handle = $this->actHandle($session);
        if ($handle !== null) {
            $check = $this->acts->check($handle, new \DateTimeImmutable());
            if ($check->act === null || $check->target === null) {
                // Over, or not to be read now. Nobody's, and so is every next one: an open desktop
                // goes on asking as the user, and none of that may turn into the owner whose own
                // session may lie beneath. A page the person opens lets go of it: forgetOverAct().
                return null;
            }
            // On another site of a shared cookie the owner is still themselves.
            if (SiteAccess::allows($check->target, $this->site())) {
                return new UserPrincipal($check->target, $check->act);
            }
        }
        $user = $this->own($session);

        return $user === null ? null : new UserPrincipal($user);
    }

    /**
     * Whether the act this session holds can be replaced now; asked before a one-time link is spent.
     *
     * @throws ServiceUnavailableException it cannot be read, so it could not be ended either
     */
    public function assertActReadable(SessionInterface $session): void
    {
        $handle = $this->actHandle($session);
        if ($handle !== null && $this->acts->check($handle, new \DateTimeImmutable())->state === SignInState::Unavailable) {
            throw new ServiceUnavailableException();
        }
    }

    /** From here on this session acts as the user of $handle (ActingAsUser::accept()), over an act it had; $from is the site to go back to. */
    public function actUnder(SessionInterface $session, #[\SensitiveParameter] string $handle, string $from = ''): void
    {
        $this->endAct($session);
        $session->regenerate();
        self::keepAct($session, $handle);
        $segment = $session->getPayload(OsActingSegment::class);
        $segment->setFrom($from);
        $session->setPayload($segment);
    }

    /** The site whose console the owner came from to act here. */
    public function cameFrom(SessionInterface $session): string
    {
        return $session->getPayload(OsActingSegment::class)->getFrom();
    }

    /**
     * Ends the act under way here, if any, and says whether there was one; the session's own sign-in is as it was.
     *
     * @throws ServiceUnavailableException the act cannot be read now: it is kept, to be ended a moment later
     */
    public function stopActing(SessionInterface $session): bool
    {
        $acted = $this->endAct($session);
        if ($acted) {
            // Asked of the user acted as, not of whoever is here now.
            $session->setPayload(new OsAgentRequestSegment());
            $session->regenerate();
        }

        return $acted;
    }

    /** Whether this session held an act that is over; it no longer does. For a page a person opens ({@see OsActReturn}). */
    public function forgetOverAct(SessionInterface $session): bool
    {
        $handle = $this->actHandle($session);
        if ($handle === null || $this->acts->check($handle, new \DateTimeImmutable())->state !== SignInState::None) {
            return false;
        }
        self::keepAct($session, null);
        $session->regenerate();

        return true;
    }

    private function endAct(SessionInterface $session): bool
    {
        $handle = $this->actHandle($session);
        if ($handle === null) {
            return false;
        }
        $now = new \DateTimeImmutable();
        $check = $this->acts->check($handle, $now);
        if ($check->state === SignInState::Unavailable) {
            // Not known to be over: without its handle nobody could end it any more.
            throw new ServiceUnavailableException();
        }
        if ($check->act !== null) {
            $this->acts->end($check->act->id, ActingAsUser::ENDED_BY_ACTOR, $now);
        }
        self::keepAct($session, null);

        return true;
    }

    private function actHandle(SessionInterface $session): ?string
    {
        return isset($this->acts) ? $session->getPayload(OsActingSegment::class)->getHandle() : null;
    }

    private static function keepAct(SessionInterface $session, #[\SensitiveParameter] ?string $handle): void
    {
        $segment = $session->getPayload(OsActingSegment::class);
        $segment->setHandle($handle);
        $session->setPayload($segment);
    }

    /** Who signed in to this session themselves. */
    private function own(SessionInterface $session): ?PlatformUser
    {
        if (!isset($this->users)) {
            return null;
        }

        $segment = $session->getPayload(OsAdminSessionSegment::class);
        if (!$segment->isSignedIn()) {
            return null;
        }

        $user = $this->users->findById((string) $segment->getUserId());

        // Status, not the lockout: five failures on an address must not sign
        // its owner out of a session they already hold.
        if ($user === null || !$user->getStatus()->canAuthenticate() || $user->getCredentialVersion() !== $segment->getCredentialVersion()) {
            // Revoked, deleted or locked since they signed in, or given a new
            // password since (changed or reset, possibly by someone who
            // suspected this very session): drop the session rather than carry
            // an identity the store no longer stands behind.
            $this->drop($session, $segment);

            return null;
        }

        return $this->signInIsLive($session, $segment, $user) ? $user : null;
    }

    /**
     * The handle this session's own row is found by, or null (signed out, or no registry). The
     * password change hands it to SignInRegistry::keepOnly().
     */
    public function signInHandle(?SessionInterface $session): ?string
    {
        return $session === null ? null : $session->getPayload(OsAdminSessionSegment::class)->getSignInHandle();
    }

    /**
     * Whether this session's row is live. An ended one (signed out elsewhere, ended from the
     * sessions list, a password set since, unseen past the lifetime) signs the session out. A
     * registry that cannot be read refuses the request and keeps the session: one database blip
     * must not sign everybody out for good.
     */
    private function signInIsLive(SessionInterface $session, OsAdminSessionSegment $segment, PlatformUser $user): bool
    {
        if (!isset($this->signIns)) {
            return true;
        }
        $now = new \DateTimeImmutable();
        $handle = $segment->getSignInHandle();
        if ($handle === null) {
            // Signed in before the registry: signed out, to sign in once more. Giving it a row
            // on its next request was tried: two first requests at once each minted one, the
            // session kept either, and ending the row the account saw left the other one in
            // (review, os#59). One more sign-in per session at the deploy is the price.
            $this->drop($session, $segment);

            return false;
        }

        $state = $this->signIns->check($handle, $user, self::lifetimeSeconds(), $now);
        if ($state === SignInState::None) {
            $this->drop($session, $segment);
        }

        return $state === SignInState::Live;
    }

    /** The sign-in is over, and what waited to be connected to that account with it: whoever sits here next has not begun it. */
    private function drop(SessionInterface $session, OsAdminSessionSegment $segment): void
    {
        $segment->signOut();
        $session->setPayload($segment);
        if (isset($this->external)) {
            $this->external->forget($session);
        }
    }

    /** How long a session lives unseen: the session cookie's own lifetime. */
    public static function lifetimeSeconds(): int
    {
        return max(60, (int) (Environment::getEnvValue('SESSION_LIFETIME') ?? '3600'));
    }

    /**
     * The signed-in admin if they may act on the site this request is for
     * ({@see SiteAccess}), or null. Another site's user signed in on this host
     * got the shell, its skill list and the sign-in page's "already signed in"
     * redirect here, while every route behind them refused.
     */
    public function currentHere(?SessionInterface $session): ?PlatformUser
    {
        return $this->principalHere($session)?->user;
    }

    /** {@see currentHere()} with the act, when an owner is acting as the user. */
    public function principalHere(?SessionInterface $session): ?UserPrincipal
    {
        $principal = $this->currentPrincipal($session);

        return $principal !== null && $this->isLetInHere($principal->user) ? $principal : null;
    }

    /** Whether an account may use this site; {@see current()} is signed in here or on another one. */
    public function isLetInHere(PlatformUser $user): bool
    {
        return SiteAccess::allows($user, $this->site());
    }

    private function site(): ?TenantContextInterface
    {
        return isset($this->tenants) ? $this->tenants->tryGet() : null;
    }

    public function isSignedIn(?SessionInterface $session): bool
    {
        return $this->current($session) !== null;
    }

    /**
     * Bind this session to an admin.
     *
     * The session id is rotated first: the visitor arrived with an id anyone
     * could have handed them, and keeping it would let whoever planted it ride
     * the privileges they just gained.
     *
     * The sign-in gets its row in the registry, listed as $client (OsClientLabel). $keepHandle is
     * a row already moved to this password (the password change's keepOnly()): the session goes
     * on under it rather than as a new sign-in. A registry that cannot be written refuses the
     * sign-in (it throws), since a session without a row could never be ended.
     *
     * $withPassword: they have just given the account's password, which also answers for a provider's account that
     * waits to be connected to it ({@see ExternalAccounts::proven()}).
     *
     * $language: what the page they signed in on spoke ({@see OsLanguages::ofVisitor()}); '' where no page was signed in on,
     * as when a password change goes on with its session.
     */
    public function signIn(SessionInterface $session, PlatformUser $user, string $client = '', ?string $keepHandle = null, bool $withPassword = false, string $language = ''): void
    {
        // Whoever signs in here is themselves: an act under way in this session is over.
        $this->endAct($session);
        $handle = $keepHandle;
        if ($handle === null && isset($this->signIns)) {
            $handle = $this->signIns->open($user, $client, self::lifetimeSeconds(), new \DateTimeImmutable());
        }

        $segment = $session->getPayload(OsAdminSessionSegment::class);
        // A sign-in over one this session already held (the form posted from a signed-in tab, or
        // a password change whose row was not kept): nobody can present the old handle after the
        // id rotates, so its row is ended rather than listed as a session that is not there.
        $previous = $segment->getSignInHandle();
        $held = true;
        if ($previous !== null && $previous !== $handle && isset($this->signIns)) {
            $held = false;
            try {
                $held = $this->signIns->endThis($previous, SignInRegistry::ENDED_SIGNED_OUT, new \DateTimeImmutable());
            } catch (\Throwable $e) {
                FallbackErrorLogger::log('A replaced console session could not mark its row ended', ['error' => $e->getMessage()]);
            }
        }

        $session->regenerate();

        $segment->signIn($user->getId(), null, $user->getCredentialVersion());
        $segment->setSignInHandle($handle);
        $session->setPayload($segment);
        if (isset($this->external)) {
            match (true) {
                $withPassword => $this->external->proven($session, $user),
                $held => $this->external->arrived($session, $user),
                // The sign-in before this one was ended from elsewhere a moment ago: what was shown under it went with it.
                default => $this->external->forget($session),
            };
        }

        $this->introduce($user, $language);
    }

    /**
     * Whether somebody who has just signed in is to be asked about a provider's account first ({@see OsExternalSignIn::PATH}).
     * Where they were heading, $next, waits for their answer then; '' leaves what waits already.
     */
    public function asksToConnect(SessionInterface $session, string $next = ''): bool
    {
        if (!isset($this->external) || $this->external->waiting($session) === null) {
            return false;
        }
        if ($next !== '') {
            $wanted = $session->getPayload(OsExternalSignInSegment::class);
            $wanted->setAfterwards($next);
            $session->setPayload($wanted);
        }

        return true;
    }

    /**
     * Give the console what this sign-in already knows of the person: the name the account carries, and the language of
     * the page they signed in on.
     *
     * The console greeted a signed-in person with nothing, because the name it greets by is an OS preference and the
     * preference started empty, while the identity that had just signed in was carrying a display name the whole time.
     * And whoever signed in at /uk/os/login got a desktop in Ukrainian with every window in the site's own language.
     *
     * Seeded once, never overwritten: what a person says later stays ({@see OsPreferences::introduce()}).
     */
    private function introduce(PlatformUser $user, string $language): void
    {
        // Lazily built rather than injected: OsPreferences is itself container-managed and this is the only thing here
        // that needs it, so taking it as a property would make every construction of the session service drag it along.
        try {
            ($this->preferences ?? new OsPreferences())->introduce($user, $language, $this->claims ?? null);
        } catch (\Throwable $e) {
            // They are signed in by now. Without this they are greeted by no name until the next time.
            FallbackErrorLogger::log('The console could not be told who signed in', ['user' => $user->getId(), 'error' => $e->getMessage()]);
        }
    }

    /** Signing out while acting as a user ends the act, and only that. */
    public function signOut(SessionInterface $session): void
    {
        if ($this->actHandle($session) !== null) {
            $this->stopActing($session);

            return;
        }
        $segment = $session->getPayload(OsAdminSessionSegment::class);
        $handle = $segment->getSignInHandle();
        if ($handle !== null && isset($this->signIns)) {
            try {
                $this->signIns->endThis($handle, SignInRegistry::ENDED_SIGNED_OUT, new \DateTimeImmutable());
            } catch (\Throwable $e) {
                // Signing out must not fail: the session below is dropped either way, and its row,
                // no longer presented by anyone, ages out of the list within the lifetime.
                FallbackErrorLogger::log('A console sign-out could not mark its session ended', ['error' => $e->getMessage()]);
            }
        }
        $segment->signOut();
        $session->setPayload($segment);
        // An application asked this person, not whoever signs in here next. So did the page that connects a provider's account.
        $session->setPayload(new OsAgentRequestSegment());
        if (isset($this->external)) {
            $this->external->forget($session);
        }
        $session->regenerate();
    }

    /** Remember where they were going, so the sign-in can put them back. */
    public function rememberIntendedPath(SessionInterface $session, ?string $path): void
    {
        $segment = $session->getPayload(OsAdminSessionSegment::class);
        $segment->setIntendedPath($path);
        $session->setPayload($segment);
    }

    public function takeIntendedPath(?SessionInterface $session): ?string
    {
        if ($session === null) {
            return null;
        }

        $segment = $session->getPayload(OsAdminSessionSegment::class);
        $path = $segment->getIntendedPath();

        if ($path !== null) {
            $segment->setIntendedPath(null);
            $session->setPayload($segment);
        }

        return $path;
    }
}
