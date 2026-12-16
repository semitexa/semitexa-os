<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Handler\PayloadHandler;

use Semitexa\Core\Attribute\AsPayloadHandler;
use Semitexa\Core\Contract\TypedHandlerInterface;
use Semitexa\Os\Application\Payload\Request\OsSignUpPayload;
use Semitexa\Os\Application\Resource\Response\OsSignUpResource;

/** The sign-up form, while the site takes new accounts (tk-osbase-self-registration). */
#[AsPayloadHandler(payload: OsSignUpPayload::class, resource: OsSignUpResource::class)]
final class OsSignUpHandler extends OsSignUpPages implements TypedHandlerInterface
{
    public function handle(OsSignUpPayload $payload, OsSignUpResource $resource): OsSignUpResource
    {
        if (!$this->registration->isOpen()) {
            return $this->closed($resource);
        }

        return $this->page($resource, OsSignUpResource::FORM, $this->registration->signUpPath())->withTyped('', '');
    }
}
