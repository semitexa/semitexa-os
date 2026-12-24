<?php

declare(strict_types=1);

namespace Semitexa\Os\Tests\Unit\Handler;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Api\Domain\Model\MachineCredential;
use Semitexa\Api\Domain\Model\OAuthGrant;
use Semitexa\Auth\Context\AuthContextStore;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Core\Session\SessionInterface;
use Semitexa\Locale\Context\LocaleContextStore;
use Semitexa\Os\Application\Handler\PayloadHandler\PreferencesUpdateHandler;
use Semitexa\Os\Application\Handler\PayloadHandler\SettingsAppHandler;
use Semitexa\Os\Application\Payload\Request\PreferencesUpdatePayload;
use Semitexa\Os\Application\Payload\Request\SettingsAppPayload;
use Semitexa\Os\Application\Payload\Session\OsAdminSessionSegment;
use Semitexa\Os\Application\Service\InputLayoutStore;
use Semitexa\Os\Application\Service\OsAdminSession;
use Semitexa\Os\Application\Service\OsConnectedApps;
use Semitexa\Os\Application\Service\OsHomeApp;
use Semitexa\Os\Application\Service\OsPersonalTokens;
use Semitexa\Os\Application\Service\OsPreferences;
use Semitexa\Os\Application\Service\OsProductName;
use Semitexa\Os\Application\Service\OsRegistration;
use Semitexa\Os\Application\Service\OsUiApps;
use Semitexa\Os\Application\Service\OsWords;
use Semitexa\Os\Application\Service\SetLocaleSkill;
use Semitexa\Os\Application\Service\SkinStore;
use Semitexa\Platform\Settings\Domain\Contract\SettingsStoreInterface;
use Semitexa\Platform\User\Application\Service\SecurityJournal;
use Semitexa\Platform\User\Application\Service\SignInRegistry;
use Semitexa\Platform\User\Auth\UserPrincipal;
use Semitexa\Platform\User\Domain\Contract\PlatformUserRepositoryInterface;
use Semitexa\Platform\User\Domain\Enum\SecurityEventKind;
use Semitexa\Platform\User\Domain\Enum\UserRole;
use Semitexa\Platform\User\Domain\Model\PlatformUser;
use Semitexa\Platform\User\Domain\Model\SecurityEvent;
use Semitexa\Platform\User\Domain\Model\SignIn;
use Semitexa\Platform\User\Domain\Model\UserAct;
use Semitexa\Ssr\Application\Service\I18n\Translator;
use Semitexa\Testing\Traits\BuildsContainerManagedObjects;

/** Settings in the language its reader chose, and the field they choose it in. */
final class SettingsLanguageTest extends TestCase
{
    use BuildsContainerManagedObjects;

    /** Names, addresses and what is typed into another program: the same in every language. */
    private const string NOT_WORDS = '/Ada|Boss|Notes|Gone|Firefox|Linux|Safari|iOS|Claude Desktop|Claude Code|Authorization: Bearer|\/mcp|UTC|English|Semitexa OS|http:\/\/|museum\.example\.com|PLATFORM_USER_VERIFY_URL|https?/';

    /** @var array<string, mixed> the translator is one for the process: what others registered goes back */
    private array $translatorBefore = [];

    /** @var string[] */
    private array $supportedBefore = [];

    private string $localeBefore = '';

    private SettingsStoreInterface $settings;

    protected function setUp(): void
    {
        $this->translatorBefore = (new \ReflectionClass(Translator::class))->getStaticProperties();
        $this->supportedBefore = LocaleContextStore::getSupportedLocales();
        $this->localeBefore = LocaleContextStore::getLocale();
        Translator::setPackageLocaleDirs([]);
        Translator::reset();
        foreach (['en', 'uk'] as $language) {
            /** @var array<string, string> $pack */
            $pack = json_decode((string) file_get_contents(\dirname(__DIR__, 3) . "/src/Application/View/locales/{$language}.json"), true);
            Translator::getCatalog()->addMessages($language, 'os', $pack);
        }
        LocaleContextStore::setSupportedLocales(['en', 'uk']);
        LocaleContextStore::setLocale('en');
        $this->settings = self::settingsStore();
    }

    protected function tearDown(): void
    {
        Translator::reset();
        foreach ($this->translatorBefore as $property => $value) {
            (new \ReflectionProperty(Translator::class, $property))->setValue(null, $value);
        }
        LocaleContextStore::setSupportedLocales($this->supportedBefore);
        LocaleContextStore::setLocale($this->localeBefore);
    }

    #[Test]
    public function the_whole_window_is_in_the_language_its_reader_chose(): void
    {
        $english = $this->page(self::account(UserRole::Admin));
        self::assertStringContainsString('<html lang="en">', $english);
        self::assertStringContainsString('<h3>Security activity</h3>', $english);

        $this->settings->set('os', 'locale', 'uk');
        $html = $this->page(self::account(UserRole::Admin));

        self::assertStringContainsString('<html lang="uk">', $html);
        foreach (['password-form', 'token-form', 'sessions', 'connected', 'tokens', 'security-activity', 'product-name-form', 'home-app', 'site-skin-share', 'registration-open', 'language'] as $id) {
            self::assertStringContainsString('id="' . $id . '"', $html, 'every section is on the page this test reads');
        }
        self::assertSame([], self::untranslated($html));
        foreach (['<h3>Події безпеки</h3>', 'Firefox, Linux', 'Власник підключив агента: Claude Code, дозвіл від Boss', 'Відкрито, але тут не працює: посилання з листів ведуть на museum.example.com через незахищений http', 'Gone (не встановлено)'] as $text) {
            self::assertStringContainsString($text, $html);
        }

        // What its script says is handed over with it, and with that what any window's script may say.
        /** @var array<string, string> $pack */
        $pack = json_decode((string) file_get_contents(\dirname(__DIR__, 3) . '/src/Application/View/locales/uk.json'), true);
        $said = [];
        foreach ($pack as $key => $text) {
            if (preg_match('/^(?:settings\.script|window)\.(.+)$/', $key, $name) === 1) {
                $said[$name[1]] = $text;
            }
        }
        self::assertSame('Ваш сеанс завершено: перезавантажте сторінку та увійдіть.', $said['signed-out'] ?? null);
        self::assertEquals($said, json_decode((string) \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR)->getElementById('app-words')?->textContent, true));
    }

    /** The browser spec signs in as the owner, who has them (settings-language.spec.ts). */
    #[Test]
    public function the_site_s_own_fields_are_on_the_page_of_its_owner_and_admins_alone(): void
    {
        $fields = ['product-name-save', 'home-app', 'site-skin-share', 'registration-open'];
        $shown = [];
        foreach (UserRole::cases() as $role) {
            $page = $this->page(self::account($role));
            self::assertStringContainsString('id="password-form"', $page, 'the page is there');
            $shown[$role->value] = array_values(array_filter($fields, static fn (string $id): bool => str_contains($page, 'id="' . $id . '"')));
        }

        self::assertSame(['owner' => $fields, 'admin' => $fields, 'editor' => [], 'member' => []], $shown);
    }

    /** A site words the texts as it likes: words that read like a place of the page do not become one. */
    #[Test]
    public function a_site_s_wording_puts_nothing_into_the_page_but_itself(): void
    {
        $directory = \dirname(__DIR__, 3) . '/src/Application/';
        preg_match_all('/%[A-Z_]+%|__[A-Z_]+__|\{\{[a-z.-]+\}\}/', (string) file_get_contents($directory . 'Handler/PayloadHandler/SettingsAppHandler.php'), $places);
        $marks = implode(' ', array_diff(array_unique($places[0]), ['__DIR__']));
        self::assertStringContainsString('%PASSWORD_SECTION%', $marks);
        /** @var array<string, string> $pack */
        $pack = json_decode((string) file_get_contents($directory . 'View/locales/en.json'), true);
        $page = $this->page(self::account(UserRole::Admin));

        Translator::getCatalog()->addMessages('en', 'os', array_map(static fn (string $text): string => $text . ' ' . $marks, $pack));
        $reworded = $this->page(self::account(UserRole::Admin));

        self::assertStringContainsString('<h2>' . OsWords::escaped($pack['settings.title'] . ' ' . $marks) . '</h2>', $reworded);
        self::assertSame(self::elements($page), self::elements($reworded));
    }

    /** The journal's kinds are the platform's: one added there with no text here would read as a file's name for it. */
    #[Test]
    public function every_kind_of_security_event_has_a_text(): void
    {
        foreach (SecurityEventKind::cases() as $kind) {
            self::assertNotSame('', new OsWords('uk')->say('os.settings.activity.' . $kind->value, english: ''), $kind->value);
        }
    }

    #[Test]
    public function an_owner_acting_as_a_user_reads_it_in_their_language_too_and_is_offered_no_other(): void
    {
        $act = new UserAct('a', 'boss', 'ada', 'museum', 'x', new \DateTimeImmutable(), new \DateTimeImmutable('+1 hour'));
        $section = (new \ReflectionMethod(SettingsAppHandler::class, 'tokensSection'))->invoke($this->handler(self::account(UserRole::Member)), self::account(UserRole::Member), new OsWords('uk'), $act);

        self::assertIsString($section);
        self::assertStringContainsString('<option value="30">30 днів</option>', $section);
        self::assertStringContainsString('<code>Authorization: Bearer …</code> для <code class="mcp-url">/mcp</code>', $section, 'the parts a program reads are not touched');
        self::assertSame([], self::untranslated($section));
    }

    #[Test]
    public function the_language_is_a_choice_of_what_this_site_speaks(): void
    {
        self::assertSame(['en' => 'English *', 'uk' => 'Українська'], $this->languages(self::account(UserRole::Member)));

        $this->settings->set('os', 'locale', 'uk');
        self::assertSame(['en' => 'English', 'uk' => 'Українська *'], $this->languages(self::account(UserRole::Member)));

        LocaleContextStore::setSupportedLocales(['en-GB', 'en-US', 'uk']);
        $this->settings->set('os', 'locale', 'en-US');
        self::assertSame(['en-GB', 'en-US', 'uk'], array_keys($this->languages(null)), 'nobody signs in here: the console\'s own language');
        self::assertSame(1, substr_count(implode('', $this->languages(null)), '*'), 'one is chosen, however many are English');

        self::assertSame([], $this->languages(self::account(UserRole::Member, issued: true)), 'an issued password is replaced first');
        $this->settings->set('os', 'locale', '');
        LocaleContextStore::setSupportedLocales(['uk']);
        LocaleContextStore::setLocale('uk');
        self::assertSame([], $this->languages(self::account(UserRole::Member)), 'one language is no choice');
        LocaleContextStore::setLocale('en');
        self::assertSame(['uk' => 'Українська', 'en' => 'English *'], $this->languages(self::account(UserRole::Member)), 'set for the install and not offered by the site: still what is spoken now');
    }

    #[Test]
    public function a_chosen_language_is_saved_and_one_the_site_has_not_changes_nothing(): void
    {
        self::assertSame(['ok' => false, 'error' => 'The console speaks here: English, українська.'], $this->save('de', 'light'));
        self::assertFalse($this->settings->has('os', 'theme_mode'), 'refused as a whole');

        $saved = $this->save('uk', 'light');
        self::assertTrue($saved['ok']);
        self::assertSame('uk', $saved['locale'] ?? null);
        self::assertSame('uk', $this->settings->get('os', 'locale'));

        self::assertSame(['ok' => false, 'error' => 'Консоль тут говорить мовами: English, українська.'], $this->save('de'), 'and from then on it is told so in the new one');
    }

    /** On the page they are offered none; asked for past it, or in the chat, it is refused too. */
    #[Test]
    public function an_owner_acting_as_a_user_leaves_them_their_language(): void
    {
        $this->settings->set('os', 'locale', 'uk');
        $act = new UserAct('a', 'boss', 'ada', 'museum', 'x', new \DateTimeImmutable(), new \DateTimeImmutable('+1 hour'));
        $refusal = 'Мова належить користувачеві: спершу вийдіть з його акаунта.';
        $before = AuthContextStore::getUser();
        AuthContextStore::setUser(new UserPrincipal(self::account(UserRole::Admin), $act));
        try {
            self::assertSame(['ok' => false, 'error' => $refusal], $this->save('en', 'light'));
            self::assertSame($refusal, $this->createWithDependencies(SetLocaleSkill::class, ['prefs' => $this->preferences()])->invoke(['locale' => 'English']));
        } finally {
            AuthContextStore::setUser($before);
        }

        self::assertSame(['locale' => 'uk'], $this->settings->getAll('os'), 'nothing of either was written');
    }

    /** @return array<string, mixed> */
    private function save(string $locale, string $theme = ''): array
    {
        $layouts = $this->createWithDependencies(InputLayoutStore::class, ['settings' => $this->settings]);
        $handler = $this->createWithDependencies(PreferencesUpdateHandler::class, ['prefs' => $this->preferences(), 'inputLayouts' => $layouts]);
        $payload = new PreferencesUpdatePayload();
        $payload->setLocale($locale);
        $payload->setThemeMode($theme);
        $body = json_decode((string) $handler->handle($payload, new ResourceResponse())->getContent(), true);
        self::assertIsArray($body);

        /** @var array<string, mixed> $body */
        return $body;
    }

    /** @return array<string, string> what the field offers, the one it shows as chosen marked with a star; [] without a field */
    private function languages(?PlatformUser $account): array
    {
        $document = \Dom\HTMLDocument::createFromString($this->page($account), LIBXML_NOERROR);
        $offered = [];
        foreach ($document->querySelectorAll('#language option') as $option) {
            $offered[(string) $option->getAttribute('value')] = $option->textContent . ($option->hasAttribute('selected') ? ' *' : '');
        }

        return $offered;
    }

    /** @return list<string> what a person sees on the page, or hears of it, that still has Latin words */
    private static function untranslated(string $html): array
    {
        $document = \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR);
        // Without ext-intl, which this package does not ask for, a date is an English one.
        $known = \extension_loaded('intl') ? [self::NOT_WORDS] : [self::NOT_WORDS, '/\b\d{1,2} [A-Z][a-z]{2} \d{4}\b/'];
        $seen = [];
        foreach (new \Dom\XPath($document)->query('//text()[not(ancestor::*[local-name()="script" or local-name()="style"])] | //@placeholder | //@title | //@aria-label') as $node) {
            $text = trim((string) $node->nodeValue);
            if (preg_match('/[A-Za-z]/', (string) preg_replace($known, '', $text)) === 1) {
                $seen[] = $text;
            }
        }

        return $seen;
    }

    /** @return list<string> every element of the page in its order, with its id */
    private static function elements(string $html): array
    {
        $document = \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $elements = [];
        foreach ($document->querySelectorAll('*') as $element) {
            $elements[] = $element->localName . '#' . $element->getAttribute('id');
        }

        return $elements;
    }

    private function page(?PlatformUser $account): string
    {
        return (string) $this->handler($account)->handle(new SettingsAppPayload(), new ResourceResponse())->getContent();
    }

    /** The window with everything it can show: a section the test leaves out is one nobody checks. */
    private function handler(?PlatformUser $account): SettingsAppHandler
    {
        $users = new class ($account) implements PlatformUserRepositoryInterface {
            public function __construct(private ?PlatformUser $account) {}
            public function update(PlatformUser $user): void {}
            public function save(PlatformUser $user): void {}
            public function findById(string $id): ?PlatformUser { return $this->account; }
            public function findByEmail(string $email, ?string $tenantId = null): ?PlatformUser { return null; }
            public function findAll(?string $tenantId = null, bool $includeDisabled = false): array { return []; }
            public function delete(string $id): void {}
        };
        $admins = $this->createWithDependencies(OsAdminSession::class, ['users' => $users, 'preferences' => $this->preferences()]);
        $session = self::session();
        if ($account !== null) {
            $admins->signIn($session, $account, 'Firefox on Linux');
        }
        $skin = $this->createWithDependencies(SkinStore::class, ['settings' => $this->settings]);

        return $this->createWithDependencies(SettingsAppHandler::class, [
            'prefs' => $this->preferences(),
            'admins' => $admins,
            'session' => $session,
            'skin' => $skin,
            // The real one asks the site's own store for the language; this one asks the test's.
            'registration' => new class ($this->preferences()) extends OsRegistration {
                public function __construct(private OsPreferences $preferences) {}
                public function openedBySite(): bool { return true; }
                public function whyClosed(): string { return new OsWords($this->preferences->language())->say('os.settings.registration.why.not-https', ['scheme' => 'http', 'host' => 'museum.example.com']); }
            },
            'signIns' => new class extends SignInRegistry {
                public function list(PlatformUser $user, #[\SensitiveParameter] string $currentHandle, int $lifetimeSeconds, \DateTimeImmutable $now): array
                {
                    return [new SignIn('1', $now, $now, 'Firefox on Linux', true), new SignIn('2', $now, $now, '', false)];
                }
            },
            'journal' => new class extends SecurityJournal {
                public function of(string $userId, int $limit = 50): array
                {
                    $now = new \DateTimeImmutable();
                    $agent = new SecurityEvent(SecurityEventKind::OwnerConnectedAgent, $now, '', ['name' => 'Claude Code', 'by' => 'Boss']);

                    return [$agent, ...array_map(static fn (SecurityEventKind $kind): SecurityEvent => new SecurityEvent($kind, $now, 'Safari on iOS', ['sessions_ended' => 2]), SecurityEventKind::cases())];
                }
            },
            'tokens' => new class extends OsPersonalTokens {
                public function offered(?PlatformUser $user = null): bool { return true; }
                public function of(PlatformUser $user, ?UserAct $act = null): array
                {
                    $then = new \DateTimeImmutable('-1 day');

                    return [
                        new MachineCredential('1', 'Claude Desktop', 'x', createdAt: $then, expiresAt: new \DateTimeImmutable('+1 day')),
                        new MachineCredential('2', 'Claude Desktop', 'x', createdAt: $then, lastUsedAt: $then, revokedAt: $then),
                        new MachineCredential('3', 'Claude Desktop', 'x', createdAt: $then, expiresAt: $then),
                    ];
                }
            },
            'connected' => new class extends OsConnectedApps {
                public function of(PlatformUser $user): array
                {
                    $now = new \DateTimeImmutable();

                    return [new OAuthGrant('1', 'x', 'x', 'museum', 'c', 'Claude Code', 'ada', 'r', 'mcp', $now, $now)];
                }
            },
            'productName' => new class extends OsProductName {
                public function installDefault(): string { return ''; }
                public function storedSiteName(): string { return ''; }
            },
            'homeApp' => new class extends OsHomeApp {
                public function chosen(): string { return 'Gone'; }
            },
            'uiApps' => new class extends OsUiApps {
                public function titled(?SessionInterface $session): array { return ['Notes' => 'Нотатки']; }
            },
        ]);
    }

    private function preferences(): OsPreferences
    {
        return $this->createWithDependencies(OsPreferences::class, ['settings' => $this->settings, 'localeOverride' => '']);
    }

    private static function account(UserRole $role, bool $issued = false): PlatformUser
    {
        return new PlatformUser(id: 'ada', email: 'ada@museum.test', passwordHash: 'x', displayName: 'Ada', role: $role, tenantId: 'museum', passwordIssuedByOperator: $issued);
    }

    private static function session(): SessionInterface
    {
        return new class (new OsAdminSessionSegment()) implements SessionInterface {
            public function __construct(private OsAdminSessionSegment $segment) {}
            public function getPayload(string $payloadClass): object { return $payloadClass === OsAdminSessionSegment::class ? $this->segment : new $payloadClass(); } // @phpstan-ignore return.type
            public function setPayload(object $payload): void {}
            public function regenerate(): void {}
            public function get(string $key, mixed $default = null): mixed { return $default; }
            public function set(string $key, mixed $value): void {}
            public function has(string $key): bool { return false; }
            public function remove(string $key): void {}
            public function clear(): void {}
            public function getId(): string { return 'sess'; }
            public function flash(string $key, mixed $value): void {}
            public function getFlash(string $key, mixed $default = null): mixed { return $default; }
            public function save(): void {}
        };
    }

    private static function settingsStore(): SettingsStoreInterface
    {
        return new class implements SettingsStoreInterface {
            /** @var array<string, mixed> */
            private array $values = [];
            public function get(string $moduleKey, string $key): mixed { return $this->values[$key] ?? null; }
            public function set(string $moduleKey, string $key, mixed $value): void { $this->values[$key] = $value; }
            public function getForUser(string $moduleKey, string $key, string $userId): mixed { return $this->get($moduleKey, $key); }
            public function setForUser(string $moduleKey, string $key, mixed $value, string $userId): void { $this->set($moduleKey, $key, $value); }
            public function claim(string $moduleKey, string $key, mixed $expected, mixed $next): bool { return false; }
            /** @return array<string, mixed> */
            public function getAll(string $moduleKey): array { return $this->values; }
            /** @return array<string, mixed> */
            public function getAllForUser(string $moduleKey, string $userId): array { return $this->values; }
            public function remove(string $moduleKey, string $key): void { unset($this->values[$key]); }
            public function removeForUser(string $moduleKey, string $key, string $userId): void { $this->remove($moduleKey, $key); }
            public function has(string $moduleKey, string $key): bool { return isset($this->values[$key]); }
            public function hasForUser(string $moduleKey, string $key, string $userId): bool { return $this->has($moduleKey, $key); }
        };
    }
}
