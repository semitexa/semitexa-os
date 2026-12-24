<?php

declare(strict_types=1);

namespace Semitexa\Os\Tests\Unit\Asset;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** The native desktop's page for a stopped app: it has to draw itself with no app and no network. */
final class OsDesktopLauncherTest extends TestCase
{
    #[Test]
    public function the_page_loads_nothing_and_draws_every_icon_it_names(): void
    {
        $page = (string) file_get_contents(dirname(__DIR__, 3) . '/resources/os-desktop/bridge/launcher.html');

        self::assertSame(0, preg_match_all('~<(?:link|img|iframe)\b|<script[^>]+src|@import|url\(~i', $page));

        preg_match_all('~(?:\bicon:|data-icon=)"([^"]+)"~', $page, $named);
        preg_match_all('~^  "([a-z-]+)": \'<(?:path|circle|rect|line) ~m', $page, $drawn);
        $used = array_values(array_unique($named[1]));
        sort($used);
        sort($drawn[1]);
        self::assertSame(
            ['arrow-right', 'book-open', 'box', 'git-branch', 'mail', 'map', 'play', 'search', 'square-terminal'],
            $used,
        );
        self::assertSame($used, $drawn[1]);
    }
}
