<?php

declare(strict_types=1);

namespace Semitexa\Os\Tests\Unit\Service;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Locale\Context\LocaleContextStore;
use Semitexa\Os\Application\Service\OsWords;
use Semitexa\Ssr\Application\Service\I18n\Translator;

/** What a window's page, its script and its endpoints say, and where each text comes from. */
final class OsWordsTest extends TestCase
{
    private const string SRC = __DIR__ . '/../../../src/Application';

    /** What the code names by its key; the desktop's own texts and the assistant's are read by their scripts. */
    private const string GROUPS = 'settings|preferences|refused|login|agent|act|window|buttons|notes|terminal|prompts|updates|queues|users|providers|units|suggestions';

    /** @var array<string, mixed> the translator is one for the process: what others registered goes back */
    private array $translatorBefore = [];

    /** @var array{string, string} the request's language and the site's fallback: Translator::reset() sets the first */
    private array $localesBefore = ['', ''];

    protected function setUp(): void
    {
        $this->translatorBefore = (new \ReflectionClass(Translator::class))->getStaticProperties();
        $this->localesBefore = [LocaleContextStore::getLocale(), LocaleContextStore::getFallbackLocale()];
        Translator::setPackageLocaleDirs([]);
        Translator::reset();
        LocaleContextStore::setFallbackLocale('en');
    }

    protected function tearDown(): void
    {
        Translator::reset();
        foreach ($this->translatorBefore as $property => $value) {
            (new \ReflectionProperty(Translator::class, $property))->setValue(null, $value);
        }
        LocaleContextStore::setLocale($this->localesBefore[0]);
        LocaleContextStore::setFallbackLocale($this->localesBefore[1]);
    }

    #[Test]
    public function a_text_is_the_language_s_then_the_english_one_then_the_package_s_own_and_only_then_a_key(): void
    {
        self::assertSame('Settings', new OsWords('uk')->say('os.settings.title'), 'no pack is loaded here: what this package ships');
        self::assertSame('Theirs', new OsWords('uk')->say('cms.settings.title', english: 'Theirs'));
        self::assertSame('xy.settings.title', new OsWords()->say('xy.settings.title'), 'another module\'s key is never answered with this one\'s text');
        self::assertSame('os.no.such', new OsWords()->say('os.no.such'));

        self::packs();
        Translator::getCatalog()->addMessages('en', 'os', ['added' => 'Added by the site']);
        self::assertSame('Налаштування', new OsWords('uk')->say('os.settings.title'));
        self::assertSame('Added by the site', new OsWords('uk')->say('os.added'), 'not translated yet: in English');
        self::assertSame('Settings', new OsWords('pl')->say('os.settings.title'), 'no Polish pack');
    }

    #[Test]
    public function values_go_in_once_and_all_but_the_code_s_own_markup_is_escaped(): void
    {
        Translator::getCatalog()->addMessages('en', 'os', ['hello' => 'Hi <b>{{name}}</b>: {{code}}']);

        self::assertSame('Hi <b>{{code}}</b>: 7', new OsWords()->say('os.hello', ['name' => '{{code}}', 'code' => 7]), 'plain text, and a value is not read again');
        self::assertSame(
            'Hi &lt;b&gt;{{code}} &amp; &quot;I&quot;&lt;/b&gt;: <code>x</code>',
            new OsWords()->html('os.hello', ['name' => '{{code}} & "I"'], ['code' => '<code>x</code>']),
            'a site\'s own wording is escaped as the values are',
        );
    }

    #[Test]
    public function a_page_s_markup_is_filled_by_the_keys_it_names(): void
    {
        self::packs();

        self::assertSame(
            '<h2 title="Ім’я асистента">Налаштування</h2>%VALUE%{ {save} }',
            new OsWords('uk')->fill('<h2 title="{{names.assistant}}">{{title}}</h2>%VALUE%{ {save} }', 'os.settings.'),
        );

        // Words and parts together: what one of them reads like is not a place for another.
        Translator::getCatalog()->addMessages('uk', 'os', ['settings.title' => '%VALUE% {{save}}']);
        self::assertSame(
            '<h2>%VALUE% {{save}}</h2><p>{{save}} %OTHER%</p><b>Зберегти</b>',
            new OsWords('uk')->fill('<h2>{{title}}</h2><p>%VALUE%</p><b>{{save}}</b>', 'os.settings.', ['%VALUE%' => '{{save}} %OTHER%', '%OTHER%' => 'x']),
        );
    }

    #[Test]
    public function a_script_gets_every_text_under_its_prefix_whether_or_not_a_pack_is_loaded(): void
    {
        $shipped = new OsWords('uk')->under('os.settings.script.');
        self::assertSame('Saved.', $shipped['saved'] ?? null);

        self::packs();
        Translator::getCatalog()->addMessages('en', 'os', ['settings.script.added' => 'Added by the site']);
        $said = new OsWords('uk')->under('os.settings.script.');
        self::assertSame('Збережено.', $said['saved'] ?? null);
        self::assertSame('Added by the site', $said['added'] ?? null);
        self::assertEqualsCanonicalizing([...array_keys($shipped), 'added'], array_keys($said));
    }

    /** Without ext-intl, which this package does not ask for, every date is an English one. */
    #[Test]
    public function a_moment_is_written_as_the_language_writes_it_and_in_utc(): void
    {
        self::packs();
        $at = new \DateTimeImmutable('2026-12-02 01:04:00', new \DateTimeZone('Europe/Kyiv'));

        $words = new OsWords('uk');
        $december = \extension_loaded('intl') ? 'груд\.?' : 'Dec';
        self::assertMatchesRegularExpression("/^1 {$december} 2026, 23:04 UTC$/u", $words->when($at));
        self::assertMatchesRegularExpression("/^1 {$december} 2026$/u", $words->day($at));
        self::assertSame(['1 Dec 2026, 23:04 UTC', '1 Dec 2026'], [new OsWords()->when($at), new OsWords()->day($at)]);
        self::assertSame('1 Dec 2026, 23:04 UTC', new OsWords('pl')->when($at), 'beside English words, an English date');

        // A day is a day in UTC too: these two are one day in Kyiv.
        self::assertSame('1 Dec 2026, 23:04 – 23:59 UTC', new OsWords()->span($at, $at->modify('+55 minutes')));
        self::assertSame('1 Dec 2026, 23:04 – 2 Dec 2026, 00:04 UTC', new OsWords()->span($at, $at->modify('+1 hour')));
    }

    /** Without ext-intl they go by their bytes: Latin, then most of Cyrillic, "Ґ" last and "І" first. */
    #[Test]
    public function titles_go_by_the_alphabet(): void
    {
        $alphabet = ['e' => 'Notes', 'c' => 'Архів', 'b' => 'Ґанок', 'd' => 'Дошка', 'a' => 'Історія', 'f' => 'Файли'];
        $bytes = ['e' => 'Notes', 'a' => 'Історія', 'c' => 'Архів', 'd' => 'Дошка', 'f' => 'Файли', 'b' => 'Ґанок'];

        self::assertSame(
            \extension_loaded('intl') ? $alphabet : $bytes,
            OsWords::sorted(['a' => 'Історія', 'b' => 'Ґанок', 'c' => 'Архів', 'd' => 'Дошка', 'e' => 'Notes', 'f' => 'Файли']),
        );
    }

    #[Test]
    public function a_page_names_the_language_its_words_are_really_in(): void
    {
        self::packs();

        self::assertSame('uk', new OsWords('uk')->lang());
        self::assertSame('en', new OsWords('pl')->lang());

        // LOCALE_FALLBACK=uk: a Polish visitor reads Ukrainian here as on the site's own pages, and the page says so.
        LocaleContextStore::setFallbackLocale('uk');
        self::assertSame(['Налаштування', 'uk'], [new OsWords('pl')->say('os.settings.title'), new OsWords('pl')->lang()]);
        self::assertSame(['Settings', 'en'], [new OsWords('en')->say('os.settings.title'), new OsWords('en')->lang()]);
    }

    /** A text in one pack only, one that lost a value on the way, or one left in English. */
    #[Test]
    public function every_text_is_there_in_both_languages(): void
    {
        $en = self::windowTexts('en');
        $uk = self::windowTexts('uk');
        self::assertArrayHasKey('settings.title', $en);
        self::assertSame(array_keys($en), array_keys($uk));

        foreach ($en as $key => $english) {
            self::assertNotContains('', [trim($english), trim($uk[$key])], "{$key} has no words in one of the two");
            self::assertSame(self::placeholders($english), self::placeholders($uk[$key]), "{$key}: the two languages fill different values");
            self::assertSame('', self::latin($uk[$key]), "{$key} has English words in Ukrainian");
        }
    }

    /**
     * The code names a key and the packs hold the text: a key misspelt on either side is shown to a person as it is,
     * and a text nobody asks for any more is a place where the code says something else, in one language.
     */
    #[Test]
    public function every_text_the_code_asks_for_is_there(): void
    {
        $en = self::windowTexts('en');
        $asked = [];
        $families = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(self::SRC), \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof \SplFileInfo && $file->getExtension() === 'php') {
                $code = file_get_contents($file->getPathname());
                self::assertIsString($code, "{$file->getPathname()} cannot be read");
                // A form's action has a name of the same shape, and no text.
                $code = (string) preg_replace("/const NAME = 'os\.users\.[a-z-]+';/", '', $code);
                preg_match_all('/\'os\.((?:' . self::GROUPS . ')\.[a-z0-9._-]*[a-z0-9])\'/', $code, $m);
                $asked = [...$asked, ...$m[1]];
                // A code that is said where there is a text for it: 'os.updates.outcomes.' . $outcome.
                preg_match_all('/\'os\.((?:' . self::GROUPS . ')\.(?:[a-z0-9-]+\.)+)\' \. /', $code, $m);
                $families = [...$families, ...$m[1]];
            }
        }
        self::assertContains('updates.outcomes.', $families);
        self::assertContains('refused.sign-in-again', $asked, 'the scan reads the endpoints');
        self::assertContains('refused.owners-only', $asked, 'and the console\'s gate');
        foreach (['login.html.twig' => ['words', 'login.'], 'signup.html.twig' => ['words', 'login.'], 'connect.html.twig' => ['words', 'login.'], 'sign-in-providers.html.twig' => ['words', 'login.'], 'agent-request.html.twig' => ['w', 'agent.'], 'users-app.html.twig' => ['words', 'users.'], 'providers-app.html.twig' => ['words', 'providers.']] as $page => [$words, $group]) {
            $template = file_get_contents(self::SRC . '/View/templates/' . $page);
            self::assertIsString($template, "{$page} cannot be read");
            self::assertGreaterThan(0, preg_match_all("/\\b{$words}(?:\\.([a-z]+)|\\['([a-z0-9.-]+)'\\])/", $template, $m), "{$page} says something");
            $asked = [...$asked, ...array_map(static fn (string $key): string => $group . $key, array_filter([...$m[1], ...$m[2]]))];
            preg_match_all("/\\b{$words}\\['((?:[a-z-]+\\.)+)' ~ /", $template, $m);
            $families = [...$families, ...array_map(static fn (string $family): string => $group . $family, $m[1])];
        }
        foreach (['notes' => 'Notes', 'terminal' => 'Terminal', 'prompts' => 'Prompts', 'updates' => 'Updates', 'queues' => 'Queues'] as $window => $class) {
            $page = (string) file_get_contents(self::SRC . "/Handler/PayloadHandler/{$class}AppHandler.php");
            self::assertGreaterThan(0, preg_match_all('/\{\{([a-z-]+)\}\}/', $page, $m), "{$class} says something");
            $asked = [...$asked, ...array_map(static fn (string $key): string => "{$window}.{$key}", $m[1])];
        }
        self::assertSame([], array_values(array_diff($asked, array_keys($en))));
        $ofScripts = '/^(window|[a-z]+\.script)\./';
        $unasked = array_filter(array_diff(array_keys($en), $asked), static fn (string $key): bool => !array_any($families, static fn (string $family): bool => str_starts_with($key, $family)));
        self::assertSame([], array_values(array_filter($unasked, static fn (string $key): bool => preg_match('/^(settings|preferences)\./', $key) !== 1 && preg_match($ofScripts, $key) !== 1)));

        $said = [];
        foreach (['settings', 'notes', 'terminal', 'prompts', 'users', 'providers'] as $window) {
            $scripts = glob(self::SRC . "/Static/js/{$window}-*.js") ?: [];
            self::assertContains(self::SRC . "/Static/js/{$window}-app.js", $scripts);
            $script = implode("\n", array_map(file_get_contents(...), [self::SRC . '/Static/js/app-words.js', ...$scripts])); // whyNot() speaks for each of them
            preg_match_all('/\bsay\(([^{)]*)/', (string) preg_replace('~^\s*//.*$~m', '', $script), $calls);
            preg_match_all('/\'([a-z-]+)\'/', implode("\n", $calls[1]), $keys);
            foreach ($keys[1] as $key) {
                $said[] = \array_key_exists("{$window}.script.{$key}", $en) ? "{$window}.script.{$key}" : "window.{$key}"; // its own first, as OsAppHead::words() has it
            }
        }
        self::assertEqualsCanonicalizing(
            array_values(preg_grep($ofScripts, array_keys($en)) ?: []),
            array_values(array_unique($said)),
            'the scripts say what the packs hold for them, and all of it',
        );
    }

    private static function packs(): void
    {
        foreach (['en', 'uk'] as $language) {
            Translator::getCatalog()->addMessages($language, 'os', self::pack($language));
        }
    }

    /** @return array<string, string> */
    private static function pack(string $language): array
    {
        $pack = json_decode((string) file_get_contents(self::SRC . "/View/locales/{$language}.json"), true);
        self::assertIsArray($pack);

        /** @var array<string, string> $pack */
        return $pack;
    }

    /** @return array<string, string> */
    private static function windowTexts(string $language): array
    {
        return array_filter(self::pack($language), static fn (string $key): bool => preg_match('/^(' . self::GROUPS . ')\./', $key) === 1, ARRAY_FILTER_USE_KEY);
    }

    /** @return list<string> */
    private static function placeholders(string $text): array
    {
        preg_match_all('/\{\{[a-z]+\}\}/', $text, $m);
        sort($m[0]);

        return $m[0];
    }

    /** The Latin words of a Ukrainian text that are no name, no setting and no address. */
    private static function latin(string $text): string
    {
        $text = (string) preg_replace('/\{\{[a-z]+\}\}|\?token=\{token\}|PLATFORM_USER_(?:VERIFY|RESET)_URL|TENANT_…_DOMAIN|APP_URL|bin\/semitexa(?: user:(?:add --role=owner|email))?|EVENTS_ASYNC=0|QUEUE_STATS_STORE=off|semitexa\/update|https?:\/\/(?:ai\.example\.com\/v1)?|https|\bAPI\b|Claude Desktop|UTC|\bEnter\b|\bp95\b/u', '', $text);
        preg_match_all('/[A-Za-z]+/', $text, $m);

        return implode(' ', $m[0]);
    }
}
