<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Service;

use Semitexa\Core\Attribute\AsService;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Ssr\Application\Service\Extension\TwigExtensionRegistry;
use Semitexa\Ssr\Attribute\AsTwigExtension;

/**
 * `os_product_name()`: the current site's product name for the shell's title and the sign-in
 * and sign-up headings, '' when none is set (a template then keeps "Semitexa OS").
 */
#[AsService]
#[AsTwigExtension]
final class OsProductNameTwigExtension
{
    #[InjectAsReadonly]
    protected OsProductName $names;

    public function registerFunctions(): void
    {
        TwigExtensionRegistry::registerFunction('os_product_name', [$this, 'name']);
    }

    public function name(): string
    {
        return $this->names->here();
    }
}
