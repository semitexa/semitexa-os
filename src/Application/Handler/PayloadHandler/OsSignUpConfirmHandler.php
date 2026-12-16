<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Handler\PayloadHandler;

use Semitexa\Core\Attribute\AsPayloadHandler;
use Semitexa\Core\Contract\TypedHandlerInterface;
use Semitexa\Os\Application\Payload\Request\OsSignUpConfirmPayload;
use Semitexa\Os\Application\Resource\Response\OsSignUpResource;

/**
 * The page the mailed link opens. It asks for the password once more and
 * checks nothing yet: opening the link (a mail scanner does) uses nothing up.
 */
#[AsPayloadHandler(payload: OsSignUpConfirmPayload::class, resource: OsSignUpResource::class)]
final class OsSignUpConfirmHandler extends OsSignUpPages implements TypedHandlerInterface
{
    public function handle(OsSignUpConfirmPayload $payload, OsSignUpResource $resource): OsSignUpResource
    {
        if (!$this->registration->isOpen() || $payload->getToken() === '') {
            return $this->closed($resource);
        }

        return $this->page($resource, OsSignUpResource::CONFIRM, $this->registration->confirmPath())
            ->withToken($payload->getToken());
    }
}
