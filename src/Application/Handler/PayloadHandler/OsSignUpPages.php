<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Handler\PayloadHandler;

use Semitexa\Core\Attribute\InjectAsMutable;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Csrf\CsrfToken;
use Semitexa\Core\RateLimit\RateLimiter;
use Semitexa\Core\Session\SessionInterface;
use Semitexa\Os\Application\Resource\Response\OsSignUpResource;
use Semitexa\Os\Application\Service\OsAuthPolicy;
use Semitexa\Os\Application\Service\OsRegistration;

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

    /** The answer while this site has not opened registration: no page, as if there were none. */
    protected function closed(OsSignUpResource $resource): OsSignUpResource
    {
        $resource->setStatusCode(404);

        // No form, so no token: a probe of a closed site opens no session.
        return $resource
            ->withStep('closed', '', '', $this->policy->loginPath())
            ->withError(null);
    }

    protected function page(OsSignUpResource $resource, string $step, string $action, ?string $error = null): OsSignUpResource
    {
        return $resource
            ->withStep($step, $action, $this->csrfToken(), $this->policy->loginPath())
            ->withError($error);
    }

    protected function csrfHolds(string $submitted): bool
    {
        $expected = $this->csrfToken();

        return $expected !== '' && $submitted !== '' && hash_equals($expected, $submitted);
    }

    /**
     * Take one from each window for this client address; null when allowed,
     * otherwise the sentence to show. A refused attempt takes nothing.
     *
     * @param list<array{int, int}> $windows [count, seconds]
     */
    protected function limit(string $key, array $windows): ?string
    {
        $taken = [];
        foreach ($windows as [$count, $seconds]) {
            $decision = $this->limiter->attempt($key, $count, $seconds);
            if (!$decision->allowed) {
                foreach ($taken as $earlier) {
                    $this->limiter->release($earlier);
                }
                $minutes = max(1, (int) ceil($decision->retryAfter / 60));

                return sprintf('Too many tries from your network. Try again in %d minute%s.', $minutes, $minutes === 1 ? '' : 's');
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
