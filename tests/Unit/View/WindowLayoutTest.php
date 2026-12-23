<?php

declare(strict_types=1);

namespace Semitexa\Os\Tests\Unit\View;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Os\Application\Service\OsAppHead;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\Loader\ChainLoader;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFunction;

/**
 * tk-osbase-make-os-app: an app's window extends
 * @project-layouts-Os/layouts/window.html.twig. It renders the page's own
 * blocks with the UI kit's assets, the site's skin and the shell's mode, and
 * none of the shell's chrome. The site's functions are stubbed here: what is
 * proven is the layout's shape, the generated app's page check proves it live.
 */
final class WindowLayoutTest extends TestCase
{
    private const LAYOUT = '@project-layouts-Os/layouts/window.html.twig';

    #[Test]
    public function a_page_fills_its_blocks_and_gets_the_kit_s_assets(): void
    {
        $html = $this->render(<<<'TWIG'
            {% extends '@project-layouts-Os/layouts/window.html.twig' %}
            {% block title %}Reading list{% endblock %}
            {% block head_extra %}<meta name="x-extra" content="1">{% endblock %}
            {% block main %}<p id="body">Books</p>{% endblock %}
            TWIG);

        self::assertStringContainsString('<title>Reading list</title>', $html);
        self::assertStringContainsString('<meta name="x-extra" content="1">', $html);
        self::assertStringContainsString('<p id="body">Books</p>', $html);
        foreach (['[semantic_head]', '[asset_head]', '[asset_body]', 'href="/skin.css"', 'src="/os/js/app-theme-sync.js"'] as $piece) {
            self::assertStringContainsString($piece, $html, $piece);
        }
        // The same head a page written by a handler gets, over the site's skin.
        $ours = preg_replace('#/assets/os/([^"?]+)\?[^"]*#', '/os/$1', OsAppHead::html());
        $theirs = preg_replace('/>\s+</', '><', substr($html, (int) strpos($html, 'href="/skin.css"')));
        self::assertStringContainsString((string) $ours, (string) $theirs);
        self::assertStringContainsString('data-theme="studio" data-skin="paper"', $html);
        self::assertStringNotContainsString('shell', strtolower($html), 'a window has none of the shell\'s chrome');
    }

    #[Test]
    public function the_layout_s_asset_head_comes_before_the_page_s_main(): void
    {
        $html = $this->render("{% extends '" . self::LAYOUT . "' %}{% block main %}MAIN{% endblock %}");

        $head = strpos($html, '[asset_head]');
        $main = strpos($html, 'MAIN');
        $body = strpos($html, '[asset_body]');
        self::assertIsInt($head, 'asset_head is rendered');
        self::assertIsInt($main, 'the page\'s main is rendered');
        self::assertIsInt($body, 'asset_body is rendered');
        self::assertLessThan($main, $head);
        self::assertLessThan($body, $main);
    }

    private function render(string $page): string
    {
        $layouts = new FilesystemLoader();
        $layouts->addPath(dirname(__DIR__, 3) . '/src/Application/View/templates', 'project-layouts-Os');
        $twig = new Environment(new ChainLoader([new ArrayLoader(['page' => $page]), $layouts]), ['cache' => false, 'strict_variables' => false]);
        $stub = static fn (string $name): TwigFunction => new TwigFunction($name, static fn (): string => '[' . $name . ']', ['is_safe' => ['html']]);
        foreach (['semantic_head', 'asset_head', 'asset_body', 'inject_scripts'] as $name) {
            $twig->addFunction($stub($name));
        }
        $twig->addFunction(new TwigFunction('locale', static fn (): string => 'en'));
        $twig->addFunction(new TwigFunction('theme_info', static fn (): array => ['theme' => 'studio', 'skin' => 'paper']));
        $twig->addFunction(new TwigFunction('theme_skin_css', static fn (): string => '/skin.css'));
        $twig->addFunction(new TwigFunction('asset', static fn (string $path, string $module): string => '/' . $module . '/' . $path));

        return $twig->render('page');
    }
}
