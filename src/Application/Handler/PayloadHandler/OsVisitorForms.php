<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Handler\PayloadHandler;

use Semitexa\Core\Attribute\InjectAsMutable;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Csrf\CsrfToken;
use Semitexa\Core\Locale\LocaleSwitch;
use Semitexa\Core\RateLimit\RateLimitDecision;
use Semitexa\Core\RateLimit\RateLimiter;
use Semitexa\Core\Request;
use Semitexa\Core\Session\SessionInterface;
use Semitexa\Os\Application\Service\OsAuthPolicy;

/**
 * What the forms of somebody who is not signed in yet share: the CSRF check and the limit per client address.
 *
 * The generic CsrfListener guards only requests with an authenticated
 * session, and a visitor signing up has none: the token is checked here, so
 * a page elsewhere cannot sign a visitor up, or confirm an account, behind
 * their back.
 *
 * A base class, not a service: the session and the limiter are the request's
 * own (execution-scoped), and a shared service would hold one request's session.
 */
abstract class OsVisitorForms
{
    #[InjectAsMutable]
    protected SessionInterface $session;

    #[InjectAsReadonly]
    protected OsAuthPolicy $policy;

    /** Counts per client address; mutable: it reads the request it counts. */
    #[InjectAsMutable]
    protected RateLimiter $limiter;

    /** Read for who started the request, and for the name of a sign-in's client. */
    #[InjectAsMutable]
    protected Request $request;

    /** @var list<RateLimitDecision> what the last limit() took */
    private array $taken = [];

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
     * Take one from each window for this client address; null when allowed,
     * otherwise in how many minutes to try again. A refused attempt takes nothing.
     *
     * @param list<array{int, int}> $windows [count, seconds]
     */
    protected function limit(string $key, array $windows): ?int
    {
        $this->taken = [];
        foreach ($windows as [$count, $seconds]) {
            $decision = $this->limiter->attempt($key, $count, $seconds);
            if (!$decision->allowed) {
                $this->giveBack();

                return max(1, (int) ceil($decision->retryAfter / 60));
            }
            $this->taken[] = $decision;
        }

        return null;
    }

    /** What the last limit() took, where only failures are to count. */
    protected function giveBack(): void
    {
        foreach ($this->taken as $decision) {
            $this->limiter->release($decision);
        }
        $this->taken = [];
    }

    protected function csrfToken(): string
    {
        /** @var CsrfToken $token */
        $token = $this->session->getPayload(CsrfToken::class);

        return $token->getValue();
    }
}
