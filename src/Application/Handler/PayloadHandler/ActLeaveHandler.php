<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Handler\PayloadHandler;

use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Core\Attribute\AsPayloadHandler;
use Semitexa\Core\Attribute\InjectAsMutable;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Contract\TypedHandlerInterface;
use Semitexa\Core\Http\HttpStatus;
use Semitexa\Core\Session\SessionInterface;
use Semitexa\Os\Application\Payload\Request\ActLeavePayload;
use Semitexa\Os\Application\Service\OsActReturn;
use Semitexa\Os\Application\Service\OsAuthPolicy;

/** Ends acting as a user: back to the owner's own console where this browser has one here. */
#[AsPayloadHandler(payload: ActLeavePayload::class, resource: ResourceResponse::class)]
final class ActLeaveHandler implements TypedHandlerInterface
{
    #[InjectAsMutable]
    protected SessionInterface $session;

    #[InjectAsReadonly]
    protected OsAuthPolicy $policy;

    #[InjectAsReadonly]
    protected OsActReturn $return;

    public function handle(ActLeavePayload $payload, ResourceResponse $resource): ResourceResponse
    {
        $console = isset($this->session) ? $this->return->leave($this->session) : null;

        return $resource->setRedirect($console ?? $this->policy->shellPath(), HttpStatus::SeeOther->value);
    }
}
