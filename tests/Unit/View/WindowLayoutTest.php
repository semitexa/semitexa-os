<?php

declare(strict_types=1);

namespace Semitexa\Os\Tests\Unit\View;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Lifecycle\CurrentRequestStore;
use Semitexa\Core\Request;
use Semitexa\Core\Tool\AppCatalog;
use Semitexa\Core\Tool\AppWindow;
use Semitexa\Core\Tool\AsApp;
use Semitexa\Locale\Context\LocaleContextStore;
use Semitexa\Os\Application\Service\OsAppHead;
use Semitexa\Os\Application\Service\OsPersonalSetting;
use Semitexa\Os\Application\Service\OsWindowTwigExtension;
use Semitexa\Platform\User\Application\Service\CurrentAppAccess;
use Semitexa\Ssr\Application\Service\I18n\Translator;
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

    /** The apps a worker reads once, and the address: what others set goes back. */
    private mixed $catalogBefore = null;
    private ?Request $requestBefore = null;

    protected function setUp(): void
    {
        $this->catalogBefore = (new \ReflectionProperty(CurrentAppAccess::class, 'catalog'))->getValue();
        $this->requestBefore = CurrentRequestStore::get();
        CurrentAppAccess::useCatalog(new AppCatalog(classes: [OrdersFixture::class, NothingSaidFixture::class, TwinFixture::class, OtherTwinFixture::class]));
        CurrentRequestStore::clear();
    }

    protected function tearDown(): void
    {
        CurrentAppAccess::useCatalog($this->catalogBefore instanceof AppCatalog ? $this->catalogBefore : null);
        if ($this->requestBefore === null) {
            CurrentRequestStore::clear();
        } else {
            CurrentRequestStore::set($this->requestBefore);
        }
    }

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
        $whose = OsPersonalSetting::mark(OsPersonalSetting::DESKTOP);
        foreach (['[semantic_head]', '[asset_head]', '[asset_body]', 'href="/skin.css"', 'src="/os/js/app-theme-sync.js" data-account="' . $whose . '"'] as $piece) {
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

    /** @return iterable<string, array{string, string, array<string, string>}> address => what the page's root says, what its area does */
    public static function windows(): iterable
    {
        $every = ['ui-form-reset' => 'Reset', 'ui-form-cancel' => 'Cancel'];
        yield 'an app that says nothing' => ['/os/app/nothing-said', 'asks', $every];
        yield 'the main window' => ['/os/app/orders-fixture', 'asks', ['ui-form-cancel' => 'Cancel']];
        yield 'a page further in' => ['/os/app/orders-fixture/5?ref=5', 'asks', ['ui-form-cancel' => 'Cancel']];
        yield 'a window that does not ask' => ['/os/app/orders-fixture?ref=5&window=record', 'does not', $every];
        yield 'a window with one button' => ['/os/app/orders-fixture?window=quick', 'asks', []];
        yield 'a window that only shows' => ['/os/app/orders-fixture?window=look', 'does not', ['ui-form-cancel' => 'Cancel', 'ui-form-save' => 'none']];
        yield 'a name the app does not have' => ['/os/app/orders-fixture?window=30d', 'asks', ['ui-form-cancel' => 'Cancel']];
        yield 'a page of no app' => ['/os/elsewhere?window=record', 'asks', $every];
        yield 'a page of an app the catalog refuses' => ['/os/app/twin-fixture?window=record', 'asks', $every];
    }

    /**
     * One page, one app, and windows that behave as each is declared (#[AppWindow]).
     *
     * @param array<string, string> $buttons
     */
    #[Test]
    #[DataProvider('windows')]
    public function a_window_behaves_as_its_app_declares_it(string $address, string $asks, array $buttons): void
    {
        parse_str((string) parse_url($address, PHP_URL_QUERY), $query);
        CurrentRequestStore::set(new Request('GET', (string) parse_url($address, PHP_URL_PATH), [], $query, [], [], []));

        $html = $this->render("{% extends '" . self::LAYOUT . "' %}{% block main %}MAIN{% endblock %}");

        self::assertSame(1, preg_match('/<html[^>]*>/', $html, $root));
        self::assertSame($asks === 'asks', str_contains($root[0], ' data-asks-unsaved'));
        self::assertSame(['class' => 'os-window', 'ui-fill' => '', 'sx-layout' => 'stack', 'sx-gap' => '4'] + $buttons, self::attributes($html, 'main'));
    }

    #[Test]
    public function its_buttons_speak_the_page_s_language(): void
    {
        // The translator is one for the process: what others registered goes back.
        $translator = (new \ReflectionClass(Translator::class))->getStaticProperties();
        $language = LocaleContextStore::getLocale();
        Translator::setPackageLocaleDirs([]);
        Translator::reset();
        try {
            $pack = json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/src/Application/View/locales/uk.json'), true, flags: JSON_THROW_ON_ERROR);
            self::assertIsArray($pack);
            Translator::getCatalog()->addMessages('uk', 'os', $pack);
            LocaleContextStore::setLocale('uk');
            $html = $this->render("{% extends '" . self::LAYOUT . "' %}");
        } finally {
            Translator::reset();
            foreach ($translator as $property => $value) {
                (new \ReflectionProperty(Translator::class, $property))->setValue(null, $value);
            }
            LocaleContextStore::setLocale($language);
        }

        $says = self::attributes($html, 'main');
        self::assertSame(['Скинути', 'Скасувати'], [$says['ui-form-reset'] ?? null, $says['ui-form-cancel'] ?? null]);
    }

    /** A page with a top or a bottom of its own: main scrolls between them, and what fills it fills only that. */
    #[Test]
    public function a_page_s_own_top_and_bottom_stay_and_its_main_is_an_area_between_them(): void
    {
        $page = static fn (string $blocks): string => "{% extends '" . self::LAYOUT . "' %}{% block main %}MAIN{% endblock %}" . $blocks;
        $shape = static fn (string $html): string => (string) preg_replace('/\s+/', ' ', substr($html, (int) strpos($html, '<main'), (int) strpos($html, '</main>') - (int) strpos($html, '<main')));

        $middle = '<div ui-zone="middle" ui-fill sx-padding="4" sx-layout="stack" sx-gap="4" ui-form-reset="Reset" ui-form-cancel="Cancel"> MAIN </div>';
        $main = '<main class="os-window" ui-fill sx-layout="stack" sx-gap="4"> [asset_require] <div ui-zones> ';
        self::assertSame($main . '<div ui-zone="top"><h1>T</h1></div> ' . $middle . ' <div ui-zone="bottom"><b>B</b></div> </div> ', $shape($this->render($page('{% block top %}<h1>T</h1>{% endblock %}{% block bottom %}<b>B</b>{% endblock %}'))));
        self::assertSame($main . '<div ui-zone="top"><h1>T</h1></div> ' . $middle . ' </div> ', $shape($this->render($page('{% block top %}<h1>T</h1>{% endblock %}'))));
        self::assertSame($main . $middle . ' <div ui-zone="bottom"><b>B</b></div> </div> ', $shape($this->render($page('{% block bottom %}<b>B</b>{% endblock %}'))));
        $whole = '<main class="os-window" ui-fill sx-layout="stack" sx-gap="4" ui-form-reset="Reset" ui-form-cancel="Cancel"> MAIN ';
        self::assertSame($whole, $shape($this->render($page('{% block top %} {% endblock %}'))), 'a block with nothing in it is no top');
    }

    /** @return array<string, string> */
    private static function attributes(string $html, string $tag): array
    {
        self::assertSame(1, preg_match('/<' . $tag . '\b([^>]*)>/', $html, $m), $tag);
        preg_match_all('/([a-z-]+)(?:="([^"]*)")?/', $m[1], $all, PREG_SET_ORDER);

        return array_column(array_map(static fn (array $a): array => [$a[1], html_entity_decode($a[2] ?? '')], $all), 1, 0);
    }

    private function render(string $page): string
    {
        $layouts = new FilesystemLoader();
        $layouts->addPath(dirname(__DIR__, 3) . '/src/Application/View/templates', 'project-layouts-Os');
        $twig = new Environment(new ChainLoader([new ArrayLoader(['page' => $page]), $layouts]), ['cache' => false, 'strict_variables' => false]);
        $stub = static fn (string $name): TwigFunction => new TwigFunction($name, static fn (): string => '[' . $name . ']', ['is_safe' => ['html']]);
        foreach (['semantic_head', 'asset_head', 'asset_body', 'asset_require', 'inject_scripts'] as $name) {
            $twig->addFunction($stub($name));
        }
        $twig->addFunction(new TwigFunction('os_window', (new OsWindowTwigExtension())->window(...)));
        $twig->addFunction(new TwigFunction('locale', static fn (): string => 'en'));
        $twig->addFunction(new TwigFunction('theme_info', static fn (): array => ['theme' => 'studio', 'skin' => 'paper']));
        $twig->addFunction(new TwigFunction('theme_skin_css', static fn (): string => '/skin.css'));
        $twig->addFunction(new TwigFunction('asset', static fn (string $path, string $module): string => '/' . $module . '/' . $path));

        return $twig->render('page');
    }
}

#[AsApp(name: 'WindowLayoutOrders', title: 'Orders', entry: '/os/app/orders-fixture')]
#[AppWindow(buttons: ['save', 'cancel'])]
#[AppWindow('record', askUnsaved: false)]
#[AppWindow('quick', buttons: ['save'])]
#[AppWindow('look', askUnsaved: false, buttons: ['cancel'])]
final class OrdersFixture
{
}

/** Two apps of one name: the catalog vouches for neither. */
#[AsApp(name: 'WindowLayoutTwin', title: 'Twin', entry: '/os/app/twin-fixture')]
#[AppWindow('record', askUnsaved: false)]
final class TwinFixture
{
}

#[AsApp(name: 'WindowLayoutTwin', title: 'Twin', entry: '/os/app/twin-fixture')]
final class OtherTwinFixture
{
}

#[AsApp(name: 'WindowLayoutNothing', title: 'Nothing said', entry: '/os/app/nothing-said')]
final class NothingSaidFixture
{
}
