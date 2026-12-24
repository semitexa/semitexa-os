<?php

declare(strict_types=1);

namespace Semitexa\Os\Tests\Unit\Service;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Os\Application\Service\OsWords;
use Semitexa\Ssr\Application\Service\I18n\Translator;

/** What a window's page, its script and its endpoints say, and where each text comes from. */
final class OsWordsTest extends TestCase
{
    private const string SRC = __DIR__ . '/../../../src/Application';

    /** @var array<string, mixed> the translator is one for the process: what others registered goes back */
    private array $translatorBefore = [];

    protected function setUp(): void
    {
        $this->translatorBefore = (new \ReflectionClass(Translator::class))->getStaticProperties();
        Translator::setPackageLocaleDirs([]);
        Translator::reset();
    }

    protected function tearDown(): void
    {
        Translator::reset();
        foreach ($this->translatorBefore as $property => $value) {
            (new \ReflectionProperty(Translator::class, $property))->setValue(null, $value);
        }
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

    #[Test]
    public function a_moment_is_written_as_the_language_writes_it_and_in_utc(): void
    {
        self::packs();
        $at = new \DateTimeImmutable('2026-12-02 01:04:00', new \DateTimeZone('Europe/Kyiv'));

        self::assertSame('1 Dec 2026, 23:04 UTC', new OsWords()->when($at));
        self::assertMatchesRegularExpression('/^1 груд\.? 2026, 23:04 UTC$/u', new OsWords('uk')->when($at));
        self::assertSame('1 Dec 2026, 23:04 UTC', new OsWords('pl')->when($at), 'beside English words, an English date');
    }

    #[Test]
    public function titles_go_by_the_alphabet(): void
    {
        self::assertSame(
            ['e' => 'Notes', 'c' => 'Архів', 'b' => 'Ґанок', 'd' => 'Дошка', 'a' => 'Історія', 'f' => 'Файли'],
            OsWords::sorted(['a' => 'Історія', 'b' => 'Ґанок', 'c' => 'Архів', 'd' => 'Дошка', 'e' => 'Notes', 'f' => 'Файли']),
        );
    }

    #[Test]
    public function a_page_names_the_language_its_words_are_really_in(): void
    {
        self::packs();

        self::assertSame('uk', new OsWords('uk')->lang());
        self::assertSame('en', new OsWords('pl')->lang());
    }

    /** A text in one pack only, one that lost a value on the way, or one left in English. */
    #[Test]
    public function the_settings_window_has_every_text_in_both_languages(): void
    {
        $en = self::windowTexts('en');
        $uk = self::windowTexts('uk');
        self::assertArrayHasKey('settings.title', $en);
        self::assertSame(array_keys($en), array_keys($uk));

        foreach ($en as $key => $english) {
            self::assertSame(self::placeholders($english), self::placeholders($uk[$key]), "{$key}: the two languages fill different values");
            self::assertSame('', self::latin($uk[$key]), "{$key} has English words in Ukrainian");
        }
    }

    /** The code names a key and the packs hold the text: a key misspelt on either side is shown to a person as it is. */
    #[Test]
    public function every_text_the_code_asks_for_is_there(): void
    {
        $en = self::windowTexts('en');
        $asked = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::SRC, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof \SplFileInfo && $file->getExtension() === 'php') {
                preg_match_all('/\'os\.((?:settings|preferences)\.[a-z0-9._-]*[a-z0-9])\'/', (string) file_get_contents($file->getPathname()), $m);
                $asked = [...$asked, ...$m[1]];
            }
        }
        self::assertContains('settings.refused.sign-in', $asked, 'the scan reads the endpoints');
        self::assertSame([], array_values(array_diff($asked, array_keys($en))));

        $script = (string) file_get_contents(self::SRC . '/Static/js/settings-app.js');
        preg_match_all('/\bsay\(([^{)]*)/', $script, $calls);
        preg_match_all('/\'([a-z-]+)\'/', implode("\n", $calls[1]), $said);
        $held = array_filter(array_keys($en), static fn (string $key): bool => str_starts_with($key, 'settings.script.'));
        self::assertEqualsCanonicalizing(
            array_map(static fn (string $key): string => substr($key, strlen('settings.script.')), array_values($held)),
            array_values(array_unique($said[1])),
            'the script says what the packs hold for it, and all of it',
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
        return array_filter(self::pack($language), static fn (string $key): bool => preg_match('/^(settings|preferences)\./', $key) === 1, ARRAY_FILTER_USE_KEY);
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
        $text = (string) preg_replace('/\{\{[a-z]+\}\}|\?token=\{token\}|PLATFORM_USER_VERIFY_URL|https|Claude Desktop/', '', $text);
        preg_match_all('/[A-Za-z]+/', $text, $m);

        return implode(' ', $m[0]);
    }
}
