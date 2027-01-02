<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Handler\PayloadHandler;

use Semitexa\Core\Attribute\AsPayloadHandler;
use Semitexa\Core\Contract\TypedHandlerInterface;
use Semitexa\Os\Application\Payload\Request\OsConnectSubmitPayload;
use Semitexa\Os\Application\Resource\Response\OsConnectResource;
use Semitexa\Os\Application\Service\OsLanguages;
use Semitexa\Platform\User\Domain\Enum\ExternalEntryOutcome;

/** The answer to "is this account yours?": connected and signed in, or nothing is. */
#[AsPayloadHandler(payload: OsConnectSubmitPayload::class, resource: OsConnectResource::class)]
final class OsConnectSubmitHandler extends OsConnectPage implements TypedHandlerInterface
{
    public function handle(OsConnectSubmitPayload $payload, OsConnectResource $resource): OsConnectResource
    {
        $expired = fn (): OsConnectResource => $this->back($resource, ExternalEntryOutcome::Expired->value, $this->themselves() !== null);
        if (!$this->csrfHolds($payload->getCsrfToken())) {
            return $this->page($resource, 'os.login.refused.expired') ?? $expired();
        }
        $signedIn = $this->themselves();
        $next = $this->heading(); // after themselves(): a sign-in that has ended takes what waited with it
        if (!$payload->isYes()) {
            $this->accounts->forget($this->session);
            $here = $this->admins->currentHere($this->session);

            return $this->to($resource, match (true) {
                $here?->isPasswordIssuedByOperator() === true => '/os/app/settings', // the one thing they can do yet
                $here !== null => $this->policy->safeReturnPath($next),
                $next !== '' => $this->policy->loginPath() . '?' . http_build_query(['next' => $next]),
                default => $this->policy->loginPath(),
            });
        }
        // A password asked for here is guessed as at the sign-in page, so both count as one.
        $minutes = $payload->getPassword() === '' ? null : $this->limit(OsLoginSubmitHandler::FAILURES, OsLoginSubmitHandler::FAILURE_LIMITS);
        if ($minutes !== null) {
            return $this->page($resource, 'os.login.refused.network', ['minutes' => $minutes]) ?? $expired();
        }
        // Before anything is connected: the sign-in below replaces an act under way here.
        $this->admins->assertActReadable($this->session);

        $entry = $this->accounts->confirm($this->session, $this->site(), $signedIn, $payload->getPassword());
        if ($entry->outcome === ExternalEntryOutcome::NotProven) {
            return $this->page($resource, $payload->getPassword() === '' ? 'os.login.external.password-first' : 'os.login.external.wrong-password') ?? $expired();
        }
        $this->giveBack();
        $user = $entry->letIn();

        return match (true) {
            $user === null => $this->back($resource, $entry->outcome->value, $signedIn !== null),
            $user->getId() !== $signedIn?->getId() => $this->letIn($resource, $user, $next, OsLanguages::ofVisitor($this->request)),
            $next !== '' => $this->to($resource, $this->policy->safeReturnPath($next)),
            default => $this->back($resource, $entry->outcome->value, true),
        };
    }
}
