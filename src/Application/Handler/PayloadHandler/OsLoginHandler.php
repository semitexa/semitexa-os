<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Handler\PayloadHandler;

use Semitexa\Core\Attribute\AsPayloadHandler;
use Semitexa\Core\Attribute\InjectAsMutable;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Contract\TypedHandlerInterface;
use Semitexa\Core\Csrf\CsrfToken;
use Semitexa\Core\Session\SessionInterface;
use Semitexa\Os\Application\Payload\Request\OsLoginPayload;
use Semitexa\Os\Application\Resource\Response\OsLoginResource;
use Semitexa\Os\Application\Service\OsActReturn;
use Semitexa\Os\Application\Service\OsAdminSession;
use Semitexa\Os\Application\Service\OsAuthPolicy;
use Semitexa\Os\Application\Service\OsRegistration;
use Semitexa\Os\Application\Service\OsWords;

/**
 * Renders the sign-in form — or gets out of the way when there is nothing to
 * sign in to: an install that does not require auth, or a visitor who already
 * has a session, both belong in the shell rather than in front of a form.
 */
#[AsPayloadHandler(payload: OsLoginPayload::class, resource: OsLoginResource::class)]
final class OsLoginHandler implements TypedHandlerInterface
{
    #[InjectAsMutable]
    protected SessionInterface $session;

    #[InjectAsReadonly]
    protected OsAdminSession $admins;

    /** Unset where the handler is built by hand (tests): nobody acts then. */
    #[InjectAsReadonly]
    protected OsActReturn $return;

    #[InjectAsReadonly]
    protected OsAuthPolicy $policy;

    /** Unset where the handler is built by hand (tests): no sign-up link then. */
    /** Mutable: it reads the request's host. */
    #[InjectAsMutable]
    protected OsRegistration $registration;


    public function handle(OsLoginPayload $payload, OsLoginResource $resource): OsLoginResource
    {
        $next = $this->policy->safeReturnPath($payload->getNext());

        $console = isset($this->return) ? $this->return->afterOver($this->sessionOrNull()) : null;

        // Signed in for this site only: another site's user was sent back to
        // the shell, which sent them here, and could not sign in as this one.
        if (!$this->policy->isRequired() || $this->admins->currentHere($this->sessionOrNull()) !== null) {
            return $resource->setRedirect($next);
        }
        if ($console !== null) {
            return $resource->setRedirect($console);
        }

        // Signed in all the same, with an account of another site: without a word the form reads as a sign-in that was lost.
        $elsewhere = $this->admins->current($this->sessionOrNull());
        // It may name an account, and the browser's Back would show that to whoever sits there next.
        $resource->setHeader('Cache-Control', 'no-store');

        return $resource
            ->withForm(
                action: $this->policy->loginPath(),
                logoutAction: $this->policy->logoutPath(),
                csrfToken: $this->csrfToken(),
                next: $next,
            )
            ->withEmail('')
            ->withError(null)
            ->withNotice($elsewhere === null ? null : OsWords::ofVisitor()->say('os.login.other-site', ['email' => $elsewhere->getEmail()]))
            ->withSignUp(isset($this->registration) ? $this->registration->linkFromSignIn() : null);
    }

    private function sessionOrNull(): ?\Semitexa\Core\Session\SessionInterface
    {
        return isset($this->session) ? $this->session : null;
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
