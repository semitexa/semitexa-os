<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Service;

use Semitexa\Ssr\Application\Service\Asset\AssetManager;

/**
 * What the head of a window's page starts with when a handler writes the page itself: the OS's
 * typefaces, its colours, the look of `<body class="os-app">` (css/app.css) and the script that
 * follows the shell's theme and mode. The page's own `<style>` comes after it. A page made of
 * templates extends layouts/window.html.twig instead.
 */
final class OsAppHead
{
    public static function html(): string
    {
        $css = static fn (string $file): string => '<link rel="stylesheet" href="' . AssetManager::getUrl('css/' . $file, 'os') . '">';

        return $css('fonts.css') . $css('tokens.css') . $css('app.css')
            . '<script src="' . AssetManager::getUrl('js/app-theme-sync.js', 'os') . '"></script>';
    }
}
