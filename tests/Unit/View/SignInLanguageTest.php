<?php

declare(strict_types=1);

namespace Semitexa\Os\Tests\Unit\View;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Auth\Context\AuthContextStore;
use Semitexa\Core\Lifecycle\CurrentRequestStore;
use Semitexa\Core\Request;
use Semitexa\Core\Tenant\DefaultTenantContextStore;
use Semitexa\Core\Tenant\TenantContextAccess;
use Semitexa\Locale\Context\LocaleContextStore;
use Semitexa\Os\Application\Resource\Response\OsConnectResource;
use Semitexa\Os\Application\Resource\Response\OsLoginResource;
use Semitexa\Os\Application\Resource\Response\OsShellResource;
use Semitexa\Os\Application\Resource\Response\OsSignUpResource;
use Semitexa\Os\Application\Service\OsWords;
use Semitexa\Platform\Settings\Application\Service\SettingsReadCache;
use Semitexa\Platform\Settings\Domain\Model\Setting;
use Semitexa\Ssr\Application\Service\I18n\Translator;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFunction;

/** The pages a person meets before the desktop, and the question an application asks over it, in the language they read. */
final class SignInLanguageTest extends TestCase
{
    private const string SRC = __DIR__ . '/../../../src/Application/View';

    /** Names and addresses: the same in every language. */
    private const string NOT_WORDS = '/Semitexa OS|Claude|GitHub|GitLab|Anna|anna@clinic\.test|elsewhere\.example/';

    private const array ASKED = ['refusal' => '', 'id' => 'r1', 'client' => 'Claude', 'verified' => false, 'goesTo' => 'elsewhere.example', 'account' => 'anna@clinic.test', 'whyNot' => null, 'another' => false, 'back' => null, 'told' => false];

    /** @var array<string, mixed> the translator is one for the process: what others registered goes back */
    private array $translatorBefore = [];

    /** @var array{?Request, array<string, mixed>} and the request with its language: Translator::reset() makes it English */
    private array $stateBefore = [null, []];

    protected function setUp(): void
    {
        $this->stateBefore = self::state();
        $this->translatorBefore = (new \ReflectionClass(Translator::class))->getStaticProperties();
        Translator::setPackageLocaleDirs([]);
        Translator::reset();
        foreach (['en', 'uk'] as $language) {
            /** @var array<string, string> $pack */
            $pack = json_decode((string) file_get_contents(self::SRC . "/locales/{$language}.json"), true);
            Translator::getCatalog()->addMessages($language, 'os', $pack);
        }
    }

    protected function tearDown(): void
    {
        Translator::reset();
        foreach ($this->translatorBefore as $property => $value) {
            (new \ReflectionProperty(Translator::class, $property))->setValue(null, $value);
        }
        self::putBack($this->stateBefore);
    }

    /** @return iterable<string, array{string, \Closure(OsWords): array<string, mixed>, string}> the template, what it is given, a sentence of it */
    public static function pages(): iterable
    {
        $login = static fn (OsWords $words): array => new OsLoginResource()
            ->withForm('/os/login', '/os/logout', 't', '/os', $words)->withEmail('anna@clinic.test')->withNotice(null)
            ->withError($words->say('os.login.refused.network', ['minutes' => 2]))->withSignUp('/os/signup')->getRenderContext();
        yield 'signing in' => ['login.html.twig', $login, 'Забагато невдалих спроб увійти з вашої мережі. Спробуйте через 2 хв.'];

        $signUp = static fn (string $step): \Closure => static fn (OsWords $words): array => new OsSignUpResource()
            ->withStep($step, '/os/signup', 't', '/os/login', $words)->withTyped('', '')->withToken('x')->withError(null)->getRenderContext();
        foreach ([
            OsSignUpResource::FORM => 'Пароль ще раз',
            OsSignUpResource::SENT => 'Перевірте пошту.',
            OsSignUpResource::CONFIRM => 'Підтвердьте акаунт: введіть пароль, який ви вказали під час реєстрації.',
            OsSignUpResource::DONE => 'Ваш акаунт готовий.',
            'closed' => 'Цей сайт не приймає нових акаунтів.',
        ] as $step => $sentence) {
            yield "signing up: {$step}" => ['signup.html.twig', $signUp($step), $sentence];
        }

        $buttons = static fn (OsWords $words): array => array_map(static fn (string $name): array => ['says' => $words->say('os.login.external.with', ['provider' => $name]), 'path' => '/os/sign-in/' . strtolower($name)], ['GitHub', 'GitLab']);
        yield 'signing in through a provider' => ['login.html.twig', static fn (OsWords $words): array => $login($words) + ['providers' => $buttons($words)], 'Увійти через GitHub'];
        yield 'signing up through one' => ['signup.html.twig', static fn (OsWords $words): array => $signUp(OsSignUpResource::FORM)($words) + ['providers' => $buttons($words)], 'Увійти через GitLab'];
        foreach (['a password asked for' => true, 'the account just signed in to' => false] as $what => $asked) {
            yield "connecting, {$what}" => ['connect.html.twig', static fn (OsWords $words): array => new OsConnectResource()
                ->withForm($words, 'GitHub', '/os/sign-in', 't', !$asked, $asked)->withAccounts('Anna (anna@clinic.test)', 'anna@clinic.test')
                ->withProviders($buttons($words))->withError(null)->getRenderContext(), 'Ваш акаунт GitHub'];
        }
        yield 'nothing to connect any more' => ['connect.html.twig', static fn (OsWords $words): array => new OsConnectResource()->withNothing($words, '/os/login')->getRenderContext(), 'Зараз тут нічого підтверджувати. Якщо акаунт ще не під’єднано, почніть спочатку.'];

        foreach ([
            'an unknown application' => [[], 'Підключити «Claude»?'],
            'one with no name' => [['client' => ''], 'Підключити застосунок?'],
            'one the site knows' => [['verified' => true], 'Ваша відповідь піде на'],
            'whoever cannot say yes' => [['whyNot' => 'Ні.', 'back' => 'https://elsewhere.example/cb'], 'Повернутися до застосунку'],
            'whoever can with another account' => [['whyNot' => 'Ні.', 'another' => true, 'told' => true], 'Увійти з іншим акаунтом'],
            'a refused one' => [['refusal' => 'Ні.'], 'Застосунок не підключено'],
        ] as $what => [$asked, $sentence]) {
            yield $what => ['agent-request.html.twig', static fn (OsWords $words): array => ['asked' => new OsShellResource()->withAgentRequest($asked + self::ASKED, $words)->getRenderContext()['agentRequest']], $sentence];
        }
    }

    /** @param \Closure(OsWords): array<string, mixed> $given */
    #[Test]
    #[DataProvider('pages')]
    public function every_text_of_it_is_in_the_reader_s_language(string $template, \Closure $given, string $sentence): void
    {
        $english = self::texts($template, $given(new OsWords('en')));
        $ukrainian = self::texts($template, $given(new OsWords('uk')));

        self::assertContains($sentence, $ukrainian);
        self::assertCount(count($english), $ukrainian, 'nothing is lost on the way');
        self::assertSame([], array_values(preg_grep('/[A-Za-z]/', (array) preg_replace(self::NOT_WORDS, '', $ukrainian)) ?: []), 'nothing is left in English');
    }

    #[Test]
    public function the_page_names_the_language_it_is_in(): void
    {
        foreach (['uk' => 'uk', 'en' => 'en', 'pl' => 'en'] as $asked => $said) {
            $login = new OsLoginResource()->withForm('/os/login', '/os/logout', 't', '/os', new OsWords($asked))->withError(null)->withNotice(null);
            $signUp = new OsSignUpResource()->withStep(OsSignUpResource::SENT, '', 't', '/os/login', new OsWords($asked));

            self::assertStringContainsString("<html lang=\"{$said}\">", self::rendered('login.html.twig', $login->getRenderContext()));
            self::assertStringContainsString("<html lang=\"{$said}\">", self::rendered('signup.html.twig', $signUp->getRenderContext()));
        }
    }

    /**
     * A site keeps the language it was given before each person had their own: its owner's. A visitor's is
     * that of the address, whatever the site keeps.
     */
    #[Test]
    public function the_language_the_site_was_once_given_is_not_a_visitor_s(): void
    {
        [$user, $supported, $override] = [AuthContextStore::getUser(), LocaleContextStore::getSupportedLocales(), getenv('SEMITEXA_OS_LOCALE')];
        $read = new SettingsReadCache();
        $site = TenantContextAccess::tenantIdOrDefault(new DefaultTenantContextStore()->tryGet());
        try {
            AuthContextStore::setUser(null);
            putenv('SEMITEXA_OS_LOCALE');
            LocaleContextStore::setSupportedLocales(['en', 'uk']);
            $read->rememberModule($site, 'os', null, [new Setting('1', null, null, 'os', 'locale', '"uk"')]);
            foreach (['en', 'uk'] as $address) {
                LocaleContextStore::setLocale($address);
                self::assertSame('uk', OsWords::ofConsole()->lang(), 'what the site was given');

                self::assertSame($address, OsWords::ofVisitor()->lang());
                self::assertSame($address, new OsLoginResource()->withForm('/os/login', '/os/logout', 't', '/os')->getRenderContext()['lang']);
                self::assertSame($address, new OsSignUpResource()->withStep(OsSignUpResource::FORM, '/os/signup', 't', '/os/login')->getRenderContext()['lang']);
            }
        } finally {
            $read->forget($site, 'os', 'locale', null);
            LocaleContextStore::setSupportedLocales($supported);
            putenv($override === false ? 'SEMITEXA_OS_LOCALE' : "SEMITEXA_OS_LOCALE={$override}");
            AuthContextStore::setUser($user);
        }

        $handlers = preg_grep('/\/Os(Login|SignUp)[A-Za-z]*\.php$/', glob(dirname(self::SRC) . '/Handler/PayloadHandler/*.php') ?: []) ?: [];
        self::assertGreaterThan(5, count($handlers));
        foreach ($handlers as $handler) {
            $code = file_get_contents($handler);
            self::assertStringContainsString('class Os', (string) $code, "{$handler} was read");
            self::assertStringNotContainsString('ofConsole', (string) $code, basename($handler));
        }
    }

    /** @return array{?Request, array<string, mixed>} what is one for the process, as it is now, unset included */
    private static function state(): array
    {
        return [CurrentRequestStore::get(), new \ReflectionClass(LocaleContextStore::class)->getStaticProperties()];
    }

    /** @param array{?Request, array<string, mixed>} $state */
    private static function putBack(array $state): void
    {
        [$request, $locale] = $state;
        $request === null ? CurrentRequestStore::clear() : CurrentRequestStore::set($request);
        foreach ($locale as $property => $value) {
            new \ReflectionProperty(LocaleContextStore::class, $property)->setValue(null, $value);
        }
    }

    /** @return iterable<string, array{0: string, 1: string, 2: array<string, string>, 3: array<string, string>, 4: string, 5: string, 6?: bool}> */
    public static function visitors(): iterable
    {
        $header = static fn (string $accept): array => ['Accept-Language' => $accept];
        yield 'the browser asks for it, the address names none' => ['en', '/os/login', $header('uk-UA,uk;q=0.9,en;q=0.8'), [], 'uk', 'en'];
        yield 'the address names one, whatever the browser asks for' => ['uk', '/uk/os/login', $header('en'), [], 'uk', 'en'];
        yield 'the address names the default one' => ['en', '/en/os/login', $header('uk'), [], 'en', 'en'];
        yield 'they chose the default one before' => ['en', '/os/login', $header('uk'), ['locale' => 'en'], 'en', 'en'];
        yield 'they chose another before' => ['en', '/os/login', $header('en'), ['locale' => 'uk'], 'uk', 'en'];
        yield 'a choice the site does not have' => ['en', '/os/login', $header('uk'), ['locale' => 'xx'], 'uk', 'en'];
        yield 'the console has no words in the first they ask for' => ['en', '/os/login', $header('de,uk;q=0.8,en;q=0.5'), [], 'uk', 'en'];
        yield 'nor did the site find it' => ['de', '/os/login', $header('de,uk;q=0.8'), [], 'uk', 'en'];
        yield 'none of theirs' => ['en', '/os/login', $header('fr'), [], 'en', 'en'];
        yield 'the browser says nothing, on a site in Ukrainian' => ['uk', '/os/login', [], [], 'uk', 'uk'];
        yield 'no language in addresses: the one chosen before, over what the site took from the browser' => ['uk', '/os/login', $header('uk'), ['locale' => 'en'], 'en', 'en', false];
        yield 'no language in addresses: what the site found another way, over the browser' => ['uk', '/os/login', $header('en'), [], 'uk', 'en', false];
        yield 'the one chosen before, over what a listener of the site found' => ['uk', '/os/login', $header('uk'), ['locale' => 'en'], 'en', 'en'];
        yield 'what a listener of the site found, over the browser' => ['uk', '/os/login', $header('en'), [], 'uk', 'en'];
        yield 'English asked for on a site in Ukrainian' => ['uk', '/os/login', $header('en-GB,en;q=0.9'), [], 'en', 'uk'];
    }

    /**
     * @param array<string, string> $headers
     * @param array<string, string> $cookies
     */
    #[Test]
    #[DataProvider('visitors')]
    public function a_visitor_is_spoken_to_in_their_own_language(string $ofRequest, string $path, array $headers, array $cookies, string $spoken, string $default, bool $inAddress = true): void
    {
        $before = self::state();
        $override = getenv('SEMITEXA_OS_LOCALE');
        try {
            putenv('SEMITEXA_OS_LOCALE');
            LocaleContextStore::setSupportedLocales(['en', 'uk', 'de']);
            LocaleContextStore::setDefaultLocale($default);
            LocaleContextStore::setUrlPrefixEnabled($inAddress);
            LocaleContextStore::setLocale($ofRequest);
            // As a handler gets it: the language is taken off the path for the router, the address keeps it.
            CurrentRequestStore::set(new Request('GET', '/os/login', $headers, [], [], ['request_uri' => $path], $cookies));

            self::assertSame($spoken, OsWords::ofVisitor()->lang());
            self::assertSame($spoken, new OsLoginResource()->withForm('/os/login', '/os/logout', 't', '/os')->getRenderContext()['lang']);
            self::assertSame($spoken, new OsSignUpResource()->withStep(OsSignUpResource::FORM, '/os/signup', 't', '/os/login')->getRenderContext()['lang']);

            putenv('SEMITEXA_OS_LOCALE=en');
            self::assertSame('en', OsWords::ofVisitor()->lang(), 'the install was given one language');

            putenv('SEMITEXA_OS_LOCALE');
            LocaleContextStore::setSupportedLocales([$default]);
            LocaleContextStore::setLocale($default);
            self::assertSame($default, OsWords::ofVisitor()->lang(), 'the site has one language');

            // English is one of the site's by its region: a browser that asks for any English gets it.
            LocaleContextStore::setSupportedLocales(['uk', 'en-GB']);
            LocaleContextStore::setDefaultLocale('uk');
            LocaleContextStore::setLocale('uk');
            CurrentRequestStore::set(new Request('GET', '/os/login', ['Accept-Language' => 'en-US,en;q=0.9'], [], [], [], []));
            self::assertSame('en', OsWords::ofVisitor()->lang());

            // None of the site's has words: as every other page, in the language it falls back to.
            LocaleContextStore::setSupportedLocales(['fr']);
            LocaleContextStore::setDefaultLocale('fr');
            LocaleContextStore::setLocale('fr');
            LocaleContextStore::setFallbackLocale('uk');
            CurrentRequestStore::set(new Request('GET', '/os/login', ['Accept-Language' => 'en'], [], [], [], []));
            self::assertSame('uk', OsWords::ofVisitor()->lang());
        } finally {
            self::putBack($before);
            putenv($override === false ? 'SEMITEXA_OS_LOCALE' : "SEMITEXA_OS_LOCALE={$override}");
        }
    }

    /** On a site that has its language in the address, what the form answers would come back in the default one. */
    #[Test]
    public function the_form_and_the_links_keep_the_language_of_the_address(): void
    {
        foreach (self::pages() as $page => [$template, $given]) {
            if ($template === 'agent-request.html.twig') {
                continue; // of the desktop, which speaks the person's language wherever it is
            }
            $document = \Dom\HTMLDocument::createFromString(self::rendered($template, $given(new OsWords('uk'))), LIBXML_NOERROR);
            $leads = [];
            foreach ($document->querySelectorAll('form, a') as $element) {
                $leads[] = (string) ($element->getAttribute('action') ?? $element->getAttribute('href'));
            }
            self::assertNotSame([], $leads, $page);
            self::assertSame($leads, preg_grep('#^/uk/os/(login|signup|sign-in(/git(hub|lab))?)$#', $leads), $page);
        }
    }

    /**
     * What a person sees on it, or hears of it.
     *
     * @param array<string, mixed> $context
     * @return list<string>
     */
    private static function texts(string $template, array $context): array
    {
        $document = \Dom\HTMLDocument::createFromString(self::rendered($template, $context), LIBXML_NOERROR);
        $seen = [];
        foreach (new \Dom\XPath($document)->query('//text()[not(ancestor::*[local-name()="script" or local-name()="style"])] | //@placeholder | //@title | //@aria-label') as $node) {
            $seen[] = trim((string) preg_replace('/\s+/', ' ', (string) $node->nodeValue));
        }

        return array_values(array_filter($seen, static fn (string $text): bool => $text !== ''));
    }

    /** @param array<string, mixed> $context */
    private static function rendered(string $template, array $context): string
    {
        $templates = new FilesystemLoader(self::SRC . '/templates');
        $templates->addPath(self::SRC . '/templates', 'project-layouts-Os');
        $twig = new Environment($templates, ['strict_variables' => true, 'cache' => false]);
        foreach (['asset', 'os_theme_head', 'csrf_field'] as $function) {
            $twig->addFunction(new TwigFunction($function, static fn (): string => ''));
        }
        $twig->addFunction(new TwigFunction('os_product_name', static fn (): string => 'Semitexa OS'));
        $twig->addFunction(new TwigFunction('locale_url', static fn (string $path): string => '/uk' . $path));

        return $twig->render($template, $context);
    }
}
