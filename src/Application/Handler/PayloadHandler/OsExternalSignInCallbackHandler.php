<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Handler\PayloadHandler;

use Semitexa\Auth\Application\Service\ExternalSignIn;
use Semitexa\Auth\Domain\Exception\ExternalSignInException;
use Semitexa\Core\Attribute\AsPayloadHandler;
use Semitexa\Core\Attribute\InjectAsMutable;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Contract\TypedHandlerInterface;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Locale\Context\LocaleContextStore;
use Semitexa\Os\Application\Payload\Request\OsExternalSignInCallbackPayload;
use Semitexa\Os\Application\Payload\Session\OsExternalSignInSegment;
use Semitexa\Os\Application\Service\OsExternalSignIn;
use Semitexa\Os\Application\Service\OsRegistration;
use Semitexa\Platform\User\Domain\Enum\ExternalEntryOutcome;

/** Back from a provider: who it is, whose account that is here, and where they go next. */
#[AsPayloadHandler(payload: OsExternalSignInCallbackPayload::class, resource: ResourceResponse::class)]
final class OsExternalSignInCallbackHandler extends OsExternalSignInPages implements TypedHandlerInterface
{
    #[InjectAsReadonly]
    protected ExternalSignIn $signIn;

    /** Mutable: it reads the request's host. */
    #[InjectAsMutable]
    protected OsRegistration $registration;

    public function handle(OsExternalSignInCallbackPayload $payload, ResourceResponse $resource): ResourceResponse
    {
        $wanted = $this->session->getPayload(OsExternalSignInSegment::class);
        $connecting = $wanted->getConnectTo() !== '';
        if (in_array($wanted->getLanguage(), LocaleContextStore::getSupportedLocales(), true)) {
            LocaleContextStore::setLocale($wanted->getLanguage()); // and every redirect below leads to a page in it
        }
        if ($this->external->callback($payload->getProvider()) === null) {
            return $this->back($resource, 'unavailable', $connecting);
        }
        try {
            $identity = $this->signIn->finish($this->session, $payload->getProvider(), $payload->getState(), $payload->getCode(), $payload->getError());
        } catch (ExternalSignInException $e) {
            return $this->back($resource, $e->why->value, $connecting);
        }

        $user = $this->themselves(); // whichever way it goes: a sign-in that has ended takes what waited with it
        if ($connecting) {
            // Signed out meanwhile, or as somebody else: what was begun for one account is not finished for another.
            if ($user?->getId() !== $wanted->getConnectTo()) {
                return $this->back($resource, 'expired');
            }
            $entry = $this->accounts->connect($this->session, $identity, $user);
        } else {
            // Before an account is made: the sign-in below replaces an act under way here.
            $this->admins->assertActReadable($this->session);
            $entry = $this->accounts->enter($this->session, $identity, $this->site(), $this->registration->isOpen() ? $this->registration->site() : null);
        }
        $user = $entry->letIn();
        if ($entry->outcome === ExternalEntryOutcome::ToConfirm) {
            $wanted->setAfterwards($wanted->getNext()); // '' as well: this question is theirs, and no earlier one's way goes with it
            $this->session->setPayload($wanted);

            return $this->to($resource, OsExternalSignIn::PATH);
        }

        return match (true) {
            $user === null || $connecting => $this->back($resource, $entry->outcome->value, $connecting),
            default => $this->letIn($resource, $user, $wanted->getNext(), $wanted->getSpoken()),
        };
    }
}
