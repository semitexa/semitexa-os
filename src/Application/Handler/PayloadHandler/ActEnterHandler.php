<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Handler\PayloadHandler;

use Semitexa\Core\Attribute\AsPayloadHandler;
use Semitexa\Core\Attribute\InjectAsMutable;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Contract\TypedHandlerInterface;
use Semitexa\Core\Http\HttpStatus;
use Semitexa\Core\Request;
use Semitexa\Core\Session\SessionInterface;
use Semitexa\Core\Tenant\TenantContextAccess;
use Semitexa\Core\Tenant\TenantContextStoreInterface;
use Semitexa\Os\Application\Payload\Request\ActEnterPayload;
use Semitexa\Os\Application\Resource\Response\OsActResource;
use Semitexa\Os\Application\Service\OsAdminSession;
use Semitexa\Os\Application\Service\OsAuthPolicy;
use Semitexa\Os\Application\Service\OsClientLabel;
use Semitexa\Platform\User\Application\Service\ActingAsUser;

/** Follows the one-time link: this session acts as the user from here on, and the console opens. */
#[AsPayloadHandler(payload: ActEnterPayload::class, resource: OsActResource::class)]
final class ActEnterHandler implements TypedHandlerInterface
{
    #[InjectAsMutable]
    protected SessionInterface $session;

    #[InjectAsReadonly]
    protected OsAdminSession $admins;

    #[InjectAsReadonly]
    protected OsAuthPolicy $policy;

    #[InjectAsReadonly]
    protected ActingAsUser $acts;

    /** The site the request is for; absent without tenancy. */
    #[InjectAsReadonly(optional: true)]
    protected TenantContextStoreInterface $tenants;

    #[InjectAsMutable]
    protected Request $request;

    public function handle(ActEnterPayload $payload, OsActResource $resource): OsActResource
    {
        $resource->setHeader('Cache-Control', 'no-store');
        $resource->setHeader('Referrer-Policy', 'no-referrer');
        if ($payload->getLink() === '') {
            return $resource->setRedirect($this->policy->shellPath(), HttpStatus::SeeOther->value);
        }
        $site = isset($this->tenants) ? (string) TenantContextAccess::tenantId($this->tenants->tryGet()) : '';
        $client = OsClientLabel::of(isset($this->request) ? $this->request->getHeader('User-Agent') : null);
        $handle = isset($this->session) ? $this->acts->accept($payload->getLink(), $site, $client, new \DateTimeImmutable()) : null;
        if ($handle === null) {
            return $resource->setStatusCode(HttpStatus::Gone->value)
                ->saying('This link does not work any more', 'It works once, within a minute, on the site it was made for. Open the user again and sign in as them once more.');
        }
        $this->admins->actUnder($this->session, $handle, $payload->getFrom());

        return $resource->setRedirect($this->policy->shellPath(), HttpStatus::SeeOther->value);
    }
}
