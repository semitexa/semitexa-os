<?php

declare(strict_types=1);

namespace Semitexa\Os\Tests\Unit\Theme;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Tenant\Layer\TenantLayerInterface;
use Semitexa\Core\Tenant\Layer\TenantLayerValueInterface;
use Semitexa\Core\Tenant\TenantContextInterface;
use Semitexa\Core\Tenant\TenantContextStoreInterface;
use Semitexa\Os\Application\Service\OsAppHead;
use Semitexa\Os\Application\Service\OsThemeCss;
use Semitexa\Os\Application\Service\OsThemes;
use Semitexa\Os\Application\Service\OsThemeTwigExtension;
use Semitexa\Os\Attribute\AsOsTheme;
use Semitexa\Os\Domain\Contract\OsThemeInterface;
use Semitexa\Os\Domain\Model\Theme\OsFontFile;
use Semitexa\Os\Domain\Model\Theme\OsPalette;
use Semitexa\Os\Domain\Model\Theme\OsTheme;
use Semitexa\Os\Domain\Model\Theme\OsTypefaces;

/**
 * tk-os-app-theme: an app gives the shell its colours and typefaces through
 * #[AsOsTheme], per site, and nothing in it reaches the shell's layout.
 */
final class OsThemeTest extends TestCase
{
    private const string OS_FONTS = '/assets/os/css/fonts.css';

    private mixed $before = null;

    protected function setUp(): void
    {
        $this->before = (new \ReflectionProperty(OsThemes::class, 'factories'))->getValue();
        OsThemes::discover([], static fn (string $class): object => new \stdClass());
    }

    protected function tearDown(): void
    {
        (new \ReflectionProperty(OsThemes::class, 'factories'))->setValue(null, $this->before);
    }

    #[Test]
    public function with_no_theme_the_pages_get_the_typefaces_of_the_os_and_no_colour(): void
    {
        $head = $this->head('museum');

        self::assertSame(1, substr_count($head, '<link '));
        self::assertStringContainsString(self::OS_FONTS, $head);
        self::assertSame(0, substr_count($head, '<style'));
    }

    #[Test]
    public function a_theme_dresses_the_site_it_answers_for_and_no_other(): void
    {
        $this->discover(MuseumTheme::class);

        self::assertStringContainsString('--accent:#ff9169;', $this->head('museum'));
        foreach (['clinic', null, 'default'] as $other) {
            $head = $this->head($other);
            self::assertStringContainsString(self::OS_FONTS, $head, (string) $other);
            self::assertSame(0, substr_count($head, '<style'), (string) $other);
        }
    }

    #[Test]
    public function the_first_theme_by_order_that_answers_is_worn_and_one_that_fails_is_passed_over(): void
    {
        $this->discover(EverySiteTheme::class, MuseumTheme::class, BrokenTheme::class);

        self::assertStringContainsString('--accent:#ff9169;', $this->head('museum'), 'order 10 before 100, after the broken 1');
        self::assertStringContainsString('--accent:#112233;', $this->head(null), 'the next one, where the first has nothing');
    }

    #[Test]
    public function a_marked_class_without_the_contract_stops_the_boot(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('NotATheme does not implement OsThemeInterface.');
        $this->discover(NotATheme::class);
    }

    #[Test]
    public function a_theme_sets_variables_the_shell_reads_in_both_modes_and_writes_no_rule_of_its_own(): void
    {
        $css = OsThemeCss::of((new EverySiteTheme())->theme(''));

        self::assertSame(2, preg_match_all('/^(.+?)\{(.+)\}$/m', $css, $blocks));
        self::assertSame([':root', ':root[data-skin-mode="light"]'], $blocks[1]);

        $static = __DIR__ . '/../../../src/Application/Static/css/';
        $read = file_get_contents($static . 'shell.css') . file_get_contents($static . 'login.css');
        foreach ($blocks[2] as $declarations) {
            self::assertGreaterThan(20, preg_match_all('/(--[a-z0-9-]+):[^;]+;/', $declarations, $names));
            self::assertSame($declarations, implode('', $names[0]), 'variables and nothing else');
            foreach ($names[1] as $name) {
                self::assertMatchesRegularExpression('/var\(' . $name . '[,)]/', $read, 'the shell reads it');
            }
        }
        self::assertStringContainsString('--accent:#112233;--accent-rgb:17, 34, 51;--os-on-accent:#ffffff;', $blocks[2][0]);
        self::assertStringContainsString('--accent:#ffeedd;--accent-rgb:255, 238, 221;--os-on-accent:#101010;', $blocks[2][1]);
        self::assertStringContainsString('--os-text-2:#dedede;', $blocks[2][0], 'white 13% of the way to black, rounded');
        self::assertStringContainsString('--os-win-bar:#202020;--os-win-body:#000000;', $blocks[2][0], 'a window follows the palette');
    }

    /** #767676 is read better in white (4.54:1) than in the dark ink (4.19:1), which was judged as pure black. */
    #[Test]
    public function the_ink_on_the_accent_is_the_one_with_more_contrast(): void
    {
        $palette = static fn (string $accent): OsPalette => new OsPalette(accent: $accent, page: '#000000', panel: '#202020', line: '#808080', text: '#ffffff');
        $css = OsThemeCss::of(new OsTheme(dark: $palette('#767676'), light: $palette('#808080')));

        self::assertSame(2, preg_match_all('/--os-on-accent:(#[0-9a-f]{6});/', $css, $inks));
        self::assertSame(['#ffffff', '#101010'], $inks[1]);
    }

    #[Test]
    public function what_is_given_wins_over_what_is_derived(): void
    {
        $palette = new OsPalette('#111111', '#222222', '#333333', '#444444', '#555555', pageEnd: '#666666', glow: '#777777', text3: '#888888', windowBar: '#999999', danger: '#aaaaaa', shadow: '#bbbbbb');
        $css = OsThemeCss::of(new OsTheme($palette, $palette));

        foreach (['linear-gradient(160deg, #222222, #666666)', '--os-glow-rgb:119, 119, 119;', '--os-text-3:#888888;', '--os-win-bar:#999999;', '--os-danger:#aaaaaa;', '--os-shadow-rgb:187, 187, 187;'] as $expected) {
            self::assertSame(2, substr_count($css, $expected), $expected);
        }
        self::assertSame(0, substr_count($css, '--os-warn:'), 'not given: the OS keeps its own');
    }

    #[Test]
    public function with_all_three_typefaces_of_its_own_no_other_host_is_asked_and_its_file_is_served_by_the_module(): void
    {
        $this->discover(MuseumTheme::class);
        $head = $this->head('museum');

        self::assertSame(0, preg_match_all('#(?:https?:)?//\w#', $head), 'no other host is asked');
        self::assertMatchesRegularExpression('#@font-face\{font-family:\'Museum Display\';src:url\("/assets/museum/fonts/display\.woff2\?v=[^"]*"\) format\(\'woff2\'\);font-weight:400 800;#', $head);
        self::assertStringContainsString("--font-display:'Museum Display', Arial, sans-serif;", $head);

    }

    /** A face is loaded when a letter in it is drawn, so it is named also where a theme replaces it. */
    #[Test]
    public function the_typefaces_of_the_os_come_from_the_package(): void
    {
        $static = __DIR__ . '/../../../src/Application/Static/';
        $css = (string) file_get_contents($static . 'css/fonts.css');

        self::assertSame(27, preg_match_all("#url\('\.\./(fonts/[a-z0-9-]+\.woff2)'\)#", $css, $files));
        foreach ($files[1] as $file) {
            self::assertSame('wOF2', file_get_contents($static . $file, false, null, 0, 4), $file);
        }
        self::assertSame(27, substr_count($css, 'url('));
        $named = array_map(basename(...), $files[1]);
        sort($named);
        self::assertSame(array_map(basename(...), glob($static . 'fonts/*.woff2') ?: []), $named, 'every file is named once and none is left over');
        foreach (['IBM Plex Sans', 'IBM Plex Mono', 'Syne'] as $family) {
            self::assertStringContainsString("font-family: '{$family}'", $css);
        }
        self::assertStringContainsString('SIL OPEN FONT LICENSE Version 1.1', (string) file_get_contents($static . 'fonts/OFL.txt'));

        $layout = (string) file_get_contents(__DIR__ . '/../../../src/Application/View/templates/layouts/window.html.twig');
        self::assertStringContainsString("asset('css/fonts.css', 'os')", $layout);
        $head = OsAppHead::html();
        self::assertStringContainsString(self::OS_FONTS, $head);
        self::assertSame(0, substr_count($layout . $head, 'https://'));
    }

    /** @param \Closure(): object $make */
    #[Test]
    #[DataProvider('notValues')]
    public function a_value_that_could_carry_css_is_refused(\Closure $make): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $make();
    }

    /** @return iterable<string, array{\Closure(): object}> */
    public static function notValues(): iterable
    {
        yield 'a colour' => [static fn (): object => new OsPalette('red', '#000000', '#000000', '#000000', '#000000')];
        yield 'an optional colour' => [static fn (): object => new OsPalette('#000000', '#000000', '#000000', '#000000', '#000000', glow: "#000000;}")];
        yield 'a line break after a colour' => [static fn (): object => new OsPalette("#000000\n", '#000000', '#000000', '#000000', '#000000')];
        yield 'a typeface' => [static fn (): object => new OsTypefaces(ui: 'Arial;} .os-topbar{display:none')];
        yield 'an unclosed name' => [static fn (): object => new OsTypefaces(ui: "'Arial, sans-serif")];
        yield 'a family' => [static fn (): object => new OsFontFile("A'B", 'museum', 'fonts/a.woff2')];
        yield 'another host' => [static fn (): object => new OsFontFile('A', 'museum', 'https://fonts.example/a.woff2')];
        yield 'out of the module' => [static fn (): object => new OsFontFile('A', 'museum', '../a.woff2')];
        yield 'not a font' => [static fn (): object => new OsFontFile('A', 'museum', 'fonts/a.svg')];
        yield 'a weight' => [static fn (): object => new OsFontFile('A', 'museum', 'fonts/a.woff2', weight: 'bold;')];
    }

    #[Test]
    public function every_page_of_the_shell_takes_the_theme_after_its_stylesheets(): void
    {
        $views = __DIR__ . '/../../../src/Application/View/templates/';
        foreach (['shell.html.twig', 'login.html.twig', 'signup.html.twig'] as $template) {
            $head = strstr((string) file_get_contents($views . $template), '</head>', true);
            self::assertIsString($head);
            self::assertSame(1, substr_count($head, '{{ os_theme_head() }}'), $template);
            self::assertGreaterThan(strrpos($head, 'rel="stylesheet"'), strpos($head, '{{ os_theme_head() }}'), $template);
        }
    }

    private function discover(string ...$classes): void
    {
        OsThemes::discover($classes, static fn (string $class): object => new $class());
    }

    private function head(?string $site): string
    {
        $context = null;
        if ($site !== null) {
            $value = $this->createStub(TenantLayerValueInterface::class);
            $value->method('rawValue')->willReturn($site);
            $context = $this->createStub(TenantContextInterface::class);
            $context->method('getLayer')->willReturnCallback(static fn (TenantLayerInterface $layer): ?TenantLayerValueInterface => $layer->id() === 'organization' ? $value : null);
        }
        $store = $this->createStub(TenantContextStoreInterface::class);
        $store->method('tryGet')->willReturn($context);
        $extension = new OsThemeTwigExtension();
        (new \ReflectionProperty(OsThemeTwigExtension::class, 'tenants'))->setValue($extension, $store);

        return $extension->head();
    }
}

#[AsOsTheme(order: 10)]
final class MuseumTheme implements OsThemeInterface
{
    public function theme(string $site): ?OsTheme
    {
        $palette = new OsPalette(accent: '#ff9169', page: '#171a17', panel: '#282d26', line: '#969e8c', text: '#efefe6');

        return $site !== 'museum' ? null : new OsTheme($palette, $palette, new OsTypefaces(
            display: "'Museum Display', Arial, sans-serif",
            ui: 'Arial, sans-serif',
            mono: 'ui-monospace, monospace',
            files: [new OsFontFile('Museum Display', 'museum', 'fonts/display.woff2', '400 800')],
        ));
    }
}

#[AsOsTheme]
final class EverySiteTheme implements OsThemeInterface
{
    public function theme(string $site): OsTheme
    {
        return new OsTheme(
            dark: new OsPalette(accent: '#112233', page: '#000000', panel: '#202020', line: '#808080', text: '#ffffff'),
            light: new OsPalette(accent: '#ffeedd', page: '#ffffff', panel: '#f0f0f0', line: '#808080', text: '#000000'),
        );
    }
}

#[AsOsTheme(order: 1)]
final class BrokenTheme implements OsThemeInterface
{
    public function theme(string $site): ?OsTheme
    {
        throw new \RuntimeException('no database');
    }
}

#[AsOsTheme]
final class NotATheme {}
