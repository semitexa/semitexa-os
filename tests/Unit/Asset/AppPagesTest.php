<?php

declare(strict_types=1);

namespace Semitexa\Os\Tests\Unit\Asset;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Os\Application\Service\OsAppHead;

/**
 * The page inside a window is drawn with the OS's variables (tokens.css), so a site's theme and
 * the light or dark mode reach it as they reach the frame around it.
 */
final class AppPagesTest extends TestCase
{
    private const string SRC = __DIR__ . '/../../../src/Application/';

    #[Test]
    public function every_page_a_handler_writes_starts_with_the_head_of_the_os_and_names_no_colour(): void
    {
        $pages = 0;
        foreach (glob(self::SRC . 'Handler/PayloadHandler/*AppHandler.php') ?: [] as $file) {
            $source = (string) file_get_contents($file);
            $style = preg_match('/<style>(.*?)<\/style>/s', $source, $m) === 1 ? $m[1] : null;
            if ($style === null) {
                continue; // made of templates: layouts/window.html.twig
            }
            $pages++;
            self::assertNotSame('', trim($style), basename($file));
            self::assertStringContainsString("'__APP_HEAD__' => OsAppHead::html()", $source, basename($file));
            self::assertLessThan(strpos($source, '<style>'), strpos($source, '__APP_HEAD__'), basename($file));
            self::assertSame(0, preg_match_all('/#[0-9a-f]{3,8}\b|rgba?\(\s*\d/i', $style), basename($file) . ' has a colour of its own');
        }
        self::assertSame(7, $pages);
    }

    #[Test]
    public function the_look_of_a_page_reads_only_variables_the_os_sets(): void
    {
        $set = file_get_contents(self::SRC . 'Static/css/app.css') . file_get_contents(self::SRC . 'Static/css/tokens.css');

        self::assertGreaterThan(20, preg_match_all('/var\((--[a-z0-9-]+)\)/', $set, $read));
        foreach (array_unique($read[1]) as $name) {
            self::assertMatchesRegularExpression('/^\s*' . $name . ':/m', $set, $name);
        }
    }

    #[Test]
    public function the_head_brings_the_colours_before_the_look_and_the_shell_s_theme_last(): void
    {
        $head = OsAppHead::html();

        $at = array_map(static fn (string $file): int => (int) strpos($head, $file), ['css/tokens.css', 'css/app.css', 'js/app-theme-sync.js']);
        self::assertGreaterThan(0, $at[0]);
        self::assertSame($at, array_values(array_unique($at)));
        self::assertTrue($at[0] < $at[1] && $at[1] < $at[2]);
    }

    /** tk-os-prompts-asks-for-the-theme-twice: a window with a copy of it asked again, and resolved `auto` in another way. */
    #[Test]
    public function the_script_of_the_head_is_the_only_one_that_sets_the_mode_of_a_page(): void
    {
        $setting = [];
        foreach (glob(self::SRC . 'Static/js/*.js') ?: [] as $file) {
            $script = file_get_contents($file);
            self::assertNotFalse($script, basename($file) . ' cannot be read');
            if (preg_match('/setAttribute\(\s*.data-(?:skin-)?mode/', $script) === 1) {
                $setting[] = basename($file);
            }
        }

        self::assertSame(['app-theme-sync.js', 'shell.js'], $setting);
    }

    /** A rule whose selector was deleted leaves its declarations behind, and they take the next rule down with them. */
    #[Test]
    public function no_stylesheet_has_a_declaration_outside_a_rule(): void
    {
        $files = glob(self::SRC . 'Static/css/*.css') ?: [];
        self::assertGreaterThan(3, count($files));
        foreach ($files as $file) {
            $left = (string) preg_replace('#/\*.*?\*/#s', '', (string) file_get_contents($file));
            self::assertStringContainsString('{', $left, basename($file));
            do {
                $left = (string) preg_replace('/[^{};]*\{[^{}]*\}/', '', $left, -1, $rules);
            } while ($rules > 0);
            self::assertSame('', trim((string) preg_replace('/@(?:import|charset)[^;]*;/', '', $left)), basename($file));
        }
    }

    /** Read at 4.5:1 or better (WCAG AA) on a window, in each mode: the light accent was 4.39, its "done" 3.33 on its own tint. */
    #[Test]
    public function what_a_window_writes_can_be_read_in_both_modes(): void
    {
        $css = (string) file_get_contents(self::SRC . 'Static/css/tokens.css');
        self::assertSame(2, preg_match_all('/^(:root[^{]*)\{(.*?)^\}/ms', $css, $blocks, PREG_SET_ORDER));
        $names = ['--os-text', '--os-text-2', '--os-text-3', '--os-text-mute', '--os-text-dim', '--os-text-faint', '--accent', '--os-ok', '--os-warn', '--os-danger'];
        foreach ($blocks as [, $mode, $block]) {
            $of = static fn (string $name): string => preg_match('/^\s*' . $name . ':\s*(#[0-9a-f]{6});/m', $block, $m) === 1 ? $m[1] : self::fail("{$mode} sets no {$name}");
            foreach ($names as $name) {
                self::assertGreaterThanOrEqual(4.5, self::contrast($of($name), $of('--os-win-body')), "{$mode} {$name}");
            }
            self::assertGreaterThanOrEqual(4.5, self::contrast($of('--os-on-accent'), $of('--accent')), "{$mode} a button");
        }
    }

    private static function contrast(string $a, string $b): float
    {
        $light = static function (string $hex): float {
            $c = array_map(static fn (string $h): float => ($v = hexdec($h) / 255) <= 0.03928 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4, str_split(substr($hex, 1), 2));

            return 0.2126 * $c[0] + 0.7152 * $c[1] + 0.0722 * $c[2];
        };
        $pair = [$light($a), $light($b)];

        return (max($pair) + 0.05) / (min($pair) + 0.05);
    }
}
