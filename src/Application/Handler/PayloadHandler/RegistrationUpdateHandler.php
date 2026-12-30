<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Handler\PayloadHandler;

use Semitexa\Core\Attribute\AsPayloadHandler;
use Semitexa\Core\Attribute\InjectAsMutable;
use Semitexa\Core\Contract\TypedHandlerInterface;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Os\Application\Payload\Request\RegistrationUpdatePayload;
use Semitexa\Os\Application\Service\OsRegistration;

/**
 * Opens or closes the site's registration. Opening is refused, with the
 * reason, while it could not work: no mailer, or the default site.
 */
#[AsPayloadHandler(payload: RegistrationUpdatePayload::class, resource: ResourceResponse::class)]
final class RegistrationUpdateHandler implements TypedHandlerInterface
{
    /** Mutable: it reads the request's host. */
    #[InjectAsMutable]
    protected OsRegistration $registration;

    public function handle(RegistrationUpdatePayload $payload, ResourceResponse $resource): ResourceResponse
    {
        try {
            $this->registration->setOpen($payload->isOpen());
            $status = 200;
            // What the site chose, and why it does not work here when it does not.
            $body = ['ok' => true, 'open' => $this->registration->openedBySite(), 'why' => $this->registration->whyClosed()];
        } catch (\DomainException $e) { // the refusal, and nothing the database says
            $status = 422;
            $body = ['ok' => false, 'open' => $this->registration->openedBySite(), 'error' => $e->getMessage()];
        }

        return $resource
            ->setStatusCode($status)
            ->setContent((string) json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))
            ->setHeader('Content-Type', 'application/json');
    }
}
