<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Handler\PayloadHandler;

use Semitexa\Core\Attribute\AsPayloadHandler;
use Semitexa\Core\Contract\TypedHandlerInterface;
use Semitexa\Os\Application\Payload\Request\OsConnectPayload;
use Semitexa\Os\Application\Resource\Response\OsConnectResource;
use Semitexa\Os\Application\Service\OsWords;

/** Shows what waits to be connected in this browser, and asks. */
#[AsPayloadHandler(payload: OsConnectPayload::class, resource: OsConnectResource::class)]
final class OsConnectHandler extends OsConnectPage implements TypedHandlerInterface
{
    public function handle(OsConnectPayload $payload, OsConnectResource $resource): OsConnectResource
    {
        return $this->page($resource) ?? $resource->withNothing(OsWords::ofVisitor(), $this->policy->loginPath());
    }
}
