<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Service;

use Semitexa\Core\Attribute\AsService;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Tenant\TenantContextAccess;
use Semitexa\Core\Tenant\TenantContextStoreInterface;
use Semitexa\Ssr\Application\Service\Extension\TwigExtensionRegistry;
use Semitexa\Ssr\Application\Service\Asset\AssetManager;
use Semitexa\Ssr\Attribute\AsTwigExtension;

/**
 * `os_theme_head()`: the typefaces and the current site's theme, for the head
 * of the shell and of the sign-in pages, after their stylesheets. In the page
 * itself, so it is never drawn in the OS's colours first.
 */
#[AsService]
#[AsTwigExtension]
final class OsThemeTwigExtension
{
    /** The site the request is for; absent without tenancy. */
    #[InjectAsReadonly(optional: true)]
    protected TenantContextStoreInterface $tenants;

    public function registerFunctions(): void
    {
        TwigExtensionRegistry::registerFunction('os_theme_head', [$this, 'head'], ['is_safe' => ['html']]);
    }

    public function head(): string
    {
        $theme = OsThemes::of($this->site());
        $fonts = '<link rel="stylesheet" href="' . AssetManager::getUrl('css/fonts.css', 'os') . '">';

        return $theme === null ? $fonts : $fonts . '<style id="os-theme">' . OsThemeCss::of($theme) . '</style>';
    }

    private function site(): string
    {
        $context = isset($this->tenants) ? $this->tenants->tryGet() : null;

        return $context === null || TenantContextAccess::isDefault($context) ? '' : (string) TenantContextAccess::tenantId($context);
    }
}
