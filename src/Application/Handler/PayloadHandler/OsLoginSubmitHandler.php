<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Handler\PayloadHandler;

use Semitexa\Core\Attribute\AsPayloadHandler;
use Semitexa\Core\Attribute\InjectAsMutable;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Contract\TypedHandlerInterface;
use Semitexa\Core\Csrf\CsrfToken;
use Semitexa\Core\RateLimit\RateLimiter;
use Semitexa\Core\Request;
use Semitexa\Core\Tenant\TenantContextStoreInterface;
use Semitexa\Core\Session\SessionInterface;
use Semitexa\Os\Application\Payload\Request\OsLoginSubmitPayload;
use Semitexa\Os\Application\Resource\Response\OsLoginResource;
use Semitexa\Os\Application\Service\OsAdminSession;
use Semitexa\Os\Application\Service\OsAuthPolicy;
use Semitexa\Os\Application\Service\OsClientLabel;
use Semitexa\Os\Application\Service\OsExternalSignIn;
use Semitexa\Os\Application\Service\OsLanguages;
use Semitexa\Os\Application\Service\OsRegistration;
use Semitexa\Os\Application\Service\OsWords;
use Semitexa\Platform\User\Application\Service\UserAuthenticator;
use Semitexa\Platform\User\Domain\Service\SiteAccess;

/**
 * Checks one submitted pair and, if it holds up, opens the console.
 *
 * The generic CsrfListener cannot help here: it only guards requests that
 * already carry an authenticated session, and a sign-in by definition does not.
 * So the token is checked in this handler — otherwise a third-party page could
 * silently sign a victim into an account the attacker controls and watch what
 * they do with it.
 */
#[AsPayloadHandler(payload: OsLoginSubmitPayload::class, resource: OsLoginResource::class)]
final class OsLoginSubmitHandler implements TypedHandlerInterface
{
    /**
     * One sentence for every way a sign-in can fail. Telling the visitor which
     * half was wrong would let anyone test addresses against the site.
     */
    private const string REJECTED = 'os.login.refused.wrong';

    #[InjectAsMutable]
    protected SessionInterface $session;

    #[InjectAsReadonly]
    protected OsAdminSession $admins;

    #[InjectAsReadonly]
    protected OsAuthPolicy $policy;

    /** Unset where the handler is built by hand (tests): no sign-up link then. */
    /** Mutable: it reads the request's host. */
    #[InjectAsMutable]
    protected OsRegistration $registration;

    #[InjectAsReadonly]
    protected UserAuthenticator $authenticator;

    /** Read for the sign-in's coarse client name (OsClientLabel); unset where built by hand. */
    #[InjectAsMutable]
    protected Request $request;

    /**
     * Failed sign-ins per client address: the lockout counts guesses at one
     * account, and nothing counted one client guessing across many. Mutable:
     * it reads the request it counts (execution-scoped).
     */
    #[InjectAsMutable]
    protected RateLimiter $limiter;

    /** The site the request is for; absent without tenancy. */
    #[InjectAsReadonly(optional: true)]
    protected TenantContextStoreInterface $tenants;

    /** What counts failed sign-ins per client address, and how many it allows: [count, seconds]. */
    public const string FAILURES = 'os-login-failures';
    public const array FAILURE_LIMITS = [[10, 60], [50, 3600]];

    /** Unset where the handler is built by hand (tests): no button of a provider then. */
    #[InjectAsMutable]
    protected OsExternalSignIn $external;

    public function handle(OsLoginSubmitPayload $payload, OsLoginResource $resource): OsLoginResource
    {
        $next = $this->policy->safeReturnPath($payload->getNext());

        if (!$this->policy->isRequired()) {
            return $resource->setRedirect($next);
        }

        $email = trim($payload->getEmail());

        if (!$this->csrfHolds($payload->getCsrfToken())) {
            // Most often a form left open until the session rolled over, so say
            // what to do rather than accusing anyone of anything.
            return $this->form($resource, $email, $next, 'os.login.refused.expired');
        }

        // Counted after the CSRF check, so a page elsewhere cannot burn an
        // office's budget; taken back when the sign-in succeeds, so only
        // failures count.
        $taken = [];
        foreach (isset($this->limiter) ? self::FAILURE_LIMITS : [] as [$limit, $seconds]) {
            $decision = $this->limiter->attempt(self::FAILURES, $limit, $seconds);
            if (!$decision->allowed) {
                foreach ($taken as $earlier) {
                    $this->limiter->release($earlier);
                }

                return $this->form($resource, $email, $next, 'os.login.refused.network', ['minutes' => max(1, (int) ceil($decision->retryAfter / 60))]);
            }
            $taken[] = $decision;
        }

        $site = isset($this->tenants) ? $this->tenants->tryGet() : null;
        $attempt = $this->authenticator->attemptAt($email, $payload->getPassword(), $site);

        if (!$attempt->success || $attempt->user === null) {
            return $this->form($resource, $email, $next, self::REJECTED);
        }

        // attemptAt() only checks accounts this site accepts; kept as the
        // backstop. Its own answer ("belongs to another site") confirmed the
        // password was right, so it answers as a wrong one, and counts.
        if (!SiteAccess::allows($attempt->user, $site)) {
            return $this->form($resource, $email, $next, self::REJECTED);
        }

        foreach ($taken as $decision) {
            $this->limiter->release($decision);
        }

        $this->admins->signIn($this->session, $attempt->user, OsClientLabel::of(isset($this->request) ? $this->request->getHeader('User-Agent') : null), withPassword: true, language: OsLanguages::ofVisitor($this->request ?? null));

        $intended = $this->admins->takeIntendedPath($this->session);

        if ($this->admins->asksToConnect($this->session, $next === $this->policy->shellPath() ? '' : $next)) {
            return $resource->setRedirect(OsExternalSignIn::PATH);
        }

        // Land where the one thing they can do is: sending them to wherever they
        // were headed would show a console that refuses everything, which reads
        // as broken rather than as waiting.
        if ($attempt->user->isPasswordIssuedByOperator()) {
            return $resource->setRedirect('/os/app/settings');
        }

        return $resource->setRedirect(
            $payload->getNext() !== '' ? $next : $this->policy->safeReturnPath($intended),
        );
    }

    /** @param array<string, string|int> $params */
    private function form(OsLoginResource $resource, string $email, string $next, string $error, array $params = []): OsLoginResource
    {
        $words = OsWords::ofVisitor();

        return $resource
            ->withForm(
                action: $this->policy->loginPath(),
                logoutAction: $this->policy->logoutPath(),
                csrfToken: $this->csrfToken(),
                next: $next,
                words: $words,
            )
            ->withEmail($email)
            ->withError($words->say($error, $params))
            ->withNotice(null)
            ->withProviders(isset($this->external) ? $this->external->buttons($words, $next === $this->policy->shellPath() ? '' : $next) : [])
            ->withSignUp(isset($this->registration) ? $this->registration->linkFromSignIn() : null);
    }

    private function csrfHolds(string $submitted): bool
    {
        $expected = $this->csrfToken();

        return $expected !== '' && $submitted !== '' && hash_equals($expected, $submitted);
    }

    private function csrfToken(): string
    {
        if (!isset($this->session)) {
            return '';
        }

        /** @var CsrfToken $token */
        $token = $this->session->getPayload(CsrfToken::class);

        return $token->getValue();
    }
}
