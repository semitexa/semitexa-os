<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Handler\PayloadHandler;

use Semitexa\Core\Attribute\InjectAsMutable;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Cookie\CookieJarInterface;
use Semitexa\Core\Csrf\CsrfToken;
use Semitexa\Core\Locale\LocaleSwitch;
use Semitexa\Core\RateLimit\RateLimiter;
use Semitexa\Core\Request;
use Semitexa\Core\Session\SessionInterface;
use Semitexa\Os\Application\Resource\Response\OsSignUpResource;
use Semitexa\Os\Application\Service\OsAuthPolicy;
use Semitexa\Os\Application\Service\OsRegistration;
use Semitexa\Os\Application\Service\OsSignUpBrowser;
use Semitexa\Os\Application\Service\OsWords;

/**
 * What the four sign-up handlers share: the page while registration is
 * closed (404), the CSRF check, the limit per client address, and the page
 * itself.
 *
 * The generic CsrfListener guards only requests with an authenticated
 * session, and a visitor signing up has none: the token is checked here, so
 * a page elsewhere cannot sign a visitor up, or confirm an account, behind
 * their back.
 *
 * A base class, not a service: the session and the limiter are the request's
 * own (execution-scoped), and a shared service would hold one request's session.
 */
abstract class OsSignUpPages
{
    #[InjectAsMutable]
    protected SessionInterface $session;

    /** Mutable: it reads the request's host. */
    #[InjectAsMutable]
    protected OsRegistration $registration;

    #[InjectAsReadonly]
    protected OsAuthPolicy $policy;

    /** Counts per client address; mutable: it reads the request it counts. */
    #[InjectAsMutable]
    protected RateLimiter $limiter;

    /** Read for who started the request, and for the name of a sign-in's client. */
    #[InjectAsMutable]
    protected Request $request;

    #[InjectAsMutable]
    protected CookieJarInterface $cookies;

    /** The answer while this site has not opened registration: no page, as if there were none. */
    protected function closed(OsSignUpResource $resource): OsSignUpResource
    {
        $resource->setStatusCode(404);
        $resource->setHeader('Cache-Control', 'no-store');

        // No form, so no token: a probe of a closed site opens no session.
        return $resource
            ->withStep('closed', '', '', $this->policy->loginPath())
            ->withError(null);
    }

    /**
     * @param string|null $error the key of what is wrong
     * @param array<string, string|int> $params
     */
    protected function page(OsSignUpResource $resource, string $step, string $action, ?string $error = null, array $params = []): OsSignUpResource
    {
        $words = OsWords::ofVisitor();
        // In the reader's language, with what they typed or the link's token in it.
        $resource->setHeader('Cache-Control', 'no-store');

        return $resource
            ->withStep($step, $action, $this->csrfToken(), $this->policy->loginPath(), $words)
            ->withError($error === null ? null : $words->say($error, $params));
    }

    /**
     * For whoever brings a link that confirms nothing: the sign-up form again. Also where somebody is signed in:
     * led to the console, a person could take another's account, left open in this browser, for their own.
     */
    protected function deadLink(OsSignUpResource $resource): OsSignUpResource
    {
        return $this
            ->page($resource, OsSignUpResource::FORM, $this->registration->signUpPath(), 'os.login.signup.refused.dead-link')
            ->withTyped('', '');
    }

    /**
     * The form was sent from a page of this host, by this session. The token alone does not say so where a
     * site next door can plant a session cookie whose token it knows: sent from there, a sign-up with this
     * person's address and a password of the sender's would be bound to this browser.
     */
    protected function csrfHolds(string $submitted): bool
    {
        $expected = $this->csrfToken();

        return $expected !== '' && $submitted !== '' && hash_equals($expected, $submitted)
            && !LocaleSwitch::startedElsewhere($this->request->getHeader('Sec-Fetch-Site'));
    }

    /**
     * Whether the browser itself says that the form was sent from this host. One that says nothing (an old one,
     * or a proxy takes the header away) may sign up, and gets no link bound to it: that could be a sign-up of
     * the sender's. Over plain http, on a development host, no browser says it.
     */
    protected function saysItIsFromHere(): bool
    {
        return $this->registration->isLinkPlainHttp() || $this->request->getHeader('Sec-Fetch-Site') === 'same-origin';
    }

    protected function browser(): OsSignUpBrowser
    {
        return new OsSignUpBrowser($this->cookies, $this->registration->isLinkPlainHttp());
    }

    /**
     * Take one from each window for this client address; null when allowed,
     * otherwise in how many minutes to try again. A refused attempt takes nothing.
     *
     * @param list<array{int, int}> $windows [count, seconds]
     */
    protected function limit(string $key, array $windows): ?int
    {
        $taken = [];
        foreach ($windows as [$count, $seconds]) {
            $decision = $this->limiter->attempt($key, $count, $seconds);
            if (!$decision->allowed) {
                foreach ($taken as $earlier) {
                    $this->limiter->release($earlier);
                }

                return max(1, (int) ceil($decision->retryAfter / 60));
            }
            $taken[] = $decision;
        }

        return null;
    }

    private function csrfToken(): string
    {
        /** @var CsrfToken $token */
        $token = $this->session->getPayload(CsrfToken::class);

        return $token->getValue();
    }
}
