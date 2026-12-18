<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Service;

use Semitexa\Core\Attribute\AsService;
use Semitexa\Core\Attribute\Config;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Attribute\SatisfiesServiceContract;
use Semitexa\Core\Tenant\TenantContextAccess;
use Semitexa\Core\Tenant\TenantContextStoreInterface;
use Semitexa\Platform\Settings\Domain\Contract\SettingsStoreInterface;
use Semitexa\Platform\User\Application\Service\ProductName;
use Semitexa\Platform\User\Domain\Contract\ProductNameInterface;

/**
 * The name of the product a site runs on the shell (tk-osbase-product-branding): the shell's
 * title, the sign-in and sign-up headings, and the account mails say it. The site's own
 * setting, kept by its owner or admin in Settings, else PRODUCT_NAME, else none: with none
 * the shell reads "Semitexa OS" as before, and the mails name no product.
 *
 * A site's name is only ever read for that site: asked about another one (a mail sent while a
 * different site is current), it answers the install's default, never the current site's name.
 *
 * Worker-safe: no state of its own; the site is read from the request's tenant at call time.
 */
#[AsService]
#[SatisfiesServiceContract(of: ProductNameInterface::class)]
class OsProductName implements ProductNameInterface
{
    private const MODULE = 'os';
    private const KEY = 'product.name';

    #[Config(env: 'PRODUCT_NAME', default: '')]
    protected string $default = '';

    /** Unset where it is built by hand without one: then only PRODUCT_NAME speaks. */
    #[InjectAsReadonly(optional: true)]
    protected SettingsStoreInterface $settings;

    /** The site the request is for; absent without tenancy. */
    #[InjectAsReadonly(optional: true)]
    protected TenantContextStoreInterface $tenants;

    public function of(?string $tenantId): string
    {
        if (self::site($tenantId) !== $this->currentSite()) {
            return $this->installDefault();
        }

        return $this->here();
    }

    /** The current site's product name, or the install's default, or ''. */
    public function here(): string
    {
        $own = $this->siteName();

        return $own !== '' ? $own : $this->installDefault();
    }

    /** What the current site set itself, '' when nothing or when it cannot be read. */
    public function siteName(): string
    {
        try {
            return $this->storedSiteName();
        } catch (\Throwable) {
            return ''; // a heading never fails over its name
        }
    }

    /**
     * What the current site set itself, '' when nothing. A failed read throws: an editor that
     * shows '' for a name it could not read would offer to save that blank over the real one.
     */
    public function storedSiteName(): string
    {
        if (!isset($this->settings)) {
            return '';
        }
        $value = $this->settings->get(self::MODULE, self::KEY);

        return is_string($value) ? ProductName::clean($value) : '';
    }

    public function installDefault(): string
    {
        return ProductName::clean($this->default);
    }

    /** Sets the current site's name; '' (or only spaces) takes it away. Answers what is kept. */
    public function setSiteName(string $name): string
    {
        if (!isset($this->settings)) {
            throw new \LogicException('No settings store: the product name cannot be kept.');
        }
        $clean = ProductName::clean($name);
        if ($clean === '') {
            $this->settings->remove(self::MODULE, self::KEY);
        } else {
            $this->settings->set(self::MODULE, self::KEY, $clean);
        }

        return $clean;
    }

    private function currentSite(): string
    {
        $context = isset($this->tenants) ? $this->tenants->tryGet() : null;
        if ($context === null || TenantContextAccess::isDefault($context)) {
            return '';
        }

        return self::site(TenantContextAccess::tenantId($context));
    }

    private static function site(?string $tenantId): string
    {
        return $tenantId === null || $tenantId === 'default' ? '' : $tenantId;
    }
}
