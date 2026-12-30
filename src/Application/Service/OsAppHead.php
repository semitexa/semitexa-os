<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Service;

use Semitexa\Ssr\Application\Service\Asset\AssetManager;

/**
 * What the head of a window's page starts with when a handler writes the page itself: the OS's
 * typefaces, its colours, the look of `<body class="os-app">` (css/app.css) and the script that
 * follows the shell's theme and mode, which is told whose page it is. The page's own `<style>`
 * comes after it. A page made of templates extends layouts/window.html.twig instead.
 */
final class OsAppHead
{
    public static function html(): string
    {
        $css = static fn (string $file): string => '<link rel="stylesheet" href="' . AssetManager::getUrl('css/' . $file, 'os') . '">';

        return $css('fonts.css') . $css('tokens.css') . $css('app.css')
            . '<script src="' . AssetManager::getUrl('js/app-theme-sync.js', 'os') . '" data-account="' . self::account() . '"></script>';
    }

    /** Whose page it is: a mark that /os/preferences answers with too, and that does not say who it is. */
    public static function account(): string
    {
        return OsPersonalSetting::mark(OsPersonalSetting::DESKTOP);
    }

    /**
     * What the window's own script says: the texts under $under, with those any window's script may need
     * (`os.window.`), and the say() that reads them (js/app-words.js). It goes right before that script.
     */
    public static function words(OsWords $words, string $under): string
    {
        $texts = $words->under($under) + $words->under('os.window.');

        // JSON_HEX_TAG: "</script>" in a site's own wording must not end the data block.
        return '<script type="application/json" id="app-words">' . json_encode((object) $texts, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) . '</script>'
            . '<script src="' . AssetManager::getUrl('js/app-words.js', 'os') . '"></script>';
    }
}
