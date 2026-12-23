<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Handler\PayloadHandler;

use Semitexa\Core\Attribute\AsPayloadHandler;
use Semitexa\Core\Attribute\InjectAsMutable;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Contract\TypedHandlerInterface;
use Semitexa\Core\Http\HttpStatus;
use Semitexa\Core\Session\SessionInterface;
use Semitexa\Os\Application\Payload\Request\ActLeavePayload;
use Semitexa\Os\Application\Resource\Response\OsActResource;
use Semitexa\Os\Application\Service\OsAdminSession;
use Semitexa\Os\Application\Service\OsAuthPolicy;
use Semitexa\Os\Application\Service\OsSiteAddress;

/** Ends acting as a user: back to the owner's own console where this browser has one here. */
#[AsPayloadHandler(payload: ActLeavePayload::class, resource: OsActResource::class)]
final class ActLeaveHandler implements TypedHandlerInterface
{
    #[InjectAsMutable]
    protected SessionInterface $session;

    #[InjectAsReadonly]
    protected OsAdminSession $admins;

    #[InjectAsReadonly]
    protected OsAuthPolicy $policy;

    #[InjectAsReadonly]
    protected OsSiteAddress $sites;

    public function handle(ActLeavePayload $payload, OsActResource $resource): OsActResource
    {
        $session = isset($this->session) ? $this->session : null;
        $from = '';
        if ($session !== null) {
            $from = $this->admins->cameFrom($session);
            $this->admins->stopActing($session);
        }
        // Their own sign-in is in this session, or in the console they came from.
        $console = $this->admins->currentHere($session) !== null ? '' : (string) $this->sites->of($from);

        return $resource->setRedirect($console . $this->policy->shellPath(), HttpStatus::SeeOther->value);
    }
}
