<?php

declare(strict_types=1);

namespace Semitexa\Os\Attribute;

use Attribute;
use Semitexa\Core\Attribute\Capability;

/**
 * Marks a module's theme for the shell. The class implements OsThemeInterface;
 * it is resolved per request, so its injections are the visitor's. The first
 * theme that answers for a site is worn there, lower order asked first.
 */
#[Attribute(Attribute::TARGET_CLASS)]
#[Capability(
    id: 'os.theme',
    summary: 'An app gives the OS desktop, top bar, windows and sign-in pages its own colours and typefaces, light and dark, for all sites or for one.',
    useWhen: 'A product runs its console on Semitexa OS and it has to look like the product.',
    avoidWhen: 'One person wants another look: they pick a skin in the console, and it wins over the theme. Or the layout has to change: a theme has no say in it.',
    replaces: [
        'a stylesheet of the app that overrides .os-* rules or the shell\'s variables',
        'a copy of the shell template with other colours',
    ],
    seeAlso: 'os.shell',
    usage: <<<'USAGE'
        #[AsService]
        #[AsOsTheme]
        final class MuseumLook implements OsThemeInterface
        {
            public function theme(string $site): ?OsTheme
            {
                return $site !== 'museum' ? null : new OsTheme(
                    dark: new OsPalette(accent: '#ff9169', page: '#171a17', panel: '#282d26', line: '#969e8c', text: '#efefe6'),
                    light: new OsPalette(accent: '#b23f19', page: '#f9f9f4', panel: '#fdfdf9', line: '#6e7264', text: '#242621'),
                    type: new OsTypefaces(
                        display: "'Museum Display', Arial, sans-serif",
                        ui: 'Arial, sans-serif',
                        mono: 'ui-monospace, monospace',
                        files: [new OsFontFile('Museum Display', module: 'museum', path: 'fonts/display.woff2', weight: '400 800')],
                    ),
                );
            }
        }
        USAGE,
)]
final class AsOsTheme
{
    public function __construct(
        public readonly int $order = 100,
    ) {}
}
