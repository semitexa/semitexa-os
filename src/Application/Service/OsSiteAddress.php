<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Service;

use Semitexa\Core\Attribute\AsService;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Tenant\DefaultTenantContext;
use Semitexa\Core\Tenant\Layer\OrganizationValue;
use Semitexa\Core\Tenant\TenantContextAccess;
use Semitexa\Core\Tenant\TenantContextStoreInterface;
use Semitexa\Ssr\Application\Service\Seo\AiSitemapLocator;

/** Where a site of this install is, by its own configuration and never by what a request says. */
#[AsService]
final class OsSiteAddress
{
    /** The site the request is for; absent without tenancy. */
    #[InjectAsReadonly(optional: true)]
    protected TenantContextStoreInterface $tenants;

    /** The site this request is for; '' for the install itself. */
    public function here(): string
    {
        return isset($this->tenants) ? (string) TenantContextAccess::tenantId($this->tenants->tryGet()) : '';
    }

    /** The site's origin: '' when it is this one, null when nothing says. */
    public function of(string $tenantId): ?string
    {
        if ($this->here() === $tenantId) {
            return '';
        }
        $install = AiSitemapLocator::originUrl();
        if ($tenantId === '') {
            return $install;
        }
        $context = new DefaultTenantContext();
        $context->setLayers(new OrganizationValue($tenantId));
        $origin = AiSitemapLocator::originUrl(null, $context);

        // The install's own address is what a site without one gets; nothing of the site works there.
        return $origin === $install ? null : $origin;
    }
}
