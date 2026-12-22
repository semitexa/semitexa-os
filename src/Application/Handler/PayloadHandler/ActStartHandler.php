<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Handler\PayloadHandler;

use Semitexa\Core\Attribute\AsPayloadHandler;
use Semitexa\Core\Attribute\InjectAsMutable;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Contract\TypedHandlerInterface;
use Semitexa\Core\Http\HttpStatus;
use Semitexa\Core\Session\SessionInterface;
use Semitexa\Core\Tenant\DefaultTenantContext;
use Semitexa\Core\Tenant\Layer\OrganizationValue;
use Semitexa\Core\Tenant\TenantContextAccess;
use Semitexa\Core\Tenant\TenantContextStoreInterface;
use Semitexa\Os\Application\Payload\Request\ActEnterPayload;
use Semitexa\Os\Application\Payload\Request\ActStartPayload;
use Semitexa\Os\Application\Resource\Response\OsActResource;
use Semitexa\Os\Application\Service\OsAdminSession;
use Semitexa\Platform\User\Application\Service\ActingAsUser;
use Semitexa\Platform\User\Domain\Contract\PlatformUserRepositoryInterface;
use Semitexa\Platform\User\Domain\Exception\ActRefusedException;
use Semitexa\Ssr\Application\Service\Seo\AiSitemapLocator;

/** Starts acting as a user and sends the tab to that user's site with the one-time link. */
#[AsPayloadHandler(payload: ActStartPayload::class, resource: OsActResource::class)]
final class ActStartHandler implements TypedHandlerInterface
{
    #[InjectAsMutable]
    protected SessionInterface $session;

    #[InjectAsReadonly]
    protected OsAdminSession $admins;

    #[InjectAsReadonly]
    protected PlatformUserRepositoryInterface $users;

    #[InjectAsReadonly]
    protected ActingAsUser $acts;

    /** The site the request is for; absent without tenancy. */
    #[InjectAsReadonly(optional: true)]
    protected TenantContextStoreInterface $tenants;

    public function handle(ActStartPayload $payload, OsActResource $resource): OsActResource
    {
        $session = isset($this->session) ? $this->session : null;
        $owner = $this->admins->current($session);
        $user = $payload->getUserId() === '' ? null : $this->users->findById($payload->getUserId());
        if ($owner === null || $user === null) {
            return self::refused($resource, $owner === null ? 'Sign in to the console first.' : 'There is no such user.');
        }
        $site = $this->site($user->getTenantId());
        if ($site === null && ActingAsUser::refusal($owner, $user) === null) {
            return self::refused($resource, 'The address of the site ' . $user->getTenantId() . ' is not known here: set its TENANT_…_DOMAIN, or open Users on that site.');
        }
        try {
            $started = $this->acts->start(
                $owner,
                (string) $this->admins->signInHandle($session),
                OsAdminSession::lifetimeSeconds(),
                $user,
                $payload->getReason(),
                $payload->getMinutes(),
                new \DateTimeImmutable(),
            );
        } catch (ActRefusedException $e) {
            return self::refused($resource, $e->getMessage());
        }

        $resource->setHeader('Cache-Control', 'no-store');
        $resource->setHeader('Referrer-Policy', 'no-referrer');

        return $resource->setRedirect($site . ActEnterPayload::PATH . '?link=' . rawurlencode($started['token']), HttpStatus::SeeOther->value);
    }

    /** Where the user's site is: '' when it is this one, null when nothing says. */
    private function site(string $tenantId): ?string
    {
        if (isset($this->tenants) && TenantContextAccess::tenantId($this->tenants->tryGet()) === $tenantId) {
            return '';
        }
        $context = new DefaultTenantContext();
        $context->setLayers(new OrganizationValue($tenantId));
        $origin = AiSitemapLocator::originUrl(null, $context);

        // The install's own address is what a site without one gets; the link would not work there.
        return $origin === AiSitemapLocator::originUrl() ? null : $origin;
    }

    private static function refused(OsActResource $resource, string $why): OsActResource
    {
        return $resource->setStatusCode(HttpStatus::UnprocessableEntity->value)->saying('You are not signed in as this user', $why);
    }
}
