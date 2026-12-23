<?php

declare(strict_types=1);

namespace Semitexa\Os\Domain\Contract;

use Semitexa\Os\Domain\Model\Theme\OsTheme;

/** A module's look for the shell; the class also carries #[AsOsTheme]. */
interface OsThemeInterface
{
    /**
     * @param string $site the tenant the request is for, '' for the default one
     * @return ?OsTheme null leaves this site to the next theme, or to the look of the OS
     */
    public function theme(string $site): ?OsTheme;
}
