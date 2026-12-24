<?php

declare(strict_types=1);

namespace Semitexa\Os\Tests\Unit\Service;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Assistant\Domain\Enum\AiArgumentPolicy;
use Semitexa\Assistant\Domain\Enum\AiConfirmationMode;
use Semitexa\Assistant\Domain\Enum\AiExecutionKind;
use Semitexa\Assistant\Domain\Enum\AiRiskLevel;
use Semitexa\Assistant\Domain\Model\ScopedSkillManifest;
use Semitexa\Assistant\Domain\Model\SkillEntry;
use Semitexa\Assistant\Domain\Model\SkillManifest;
use Semitexa\Assistant\Domain\Model\SkillScope;
use Semitexa\Auth\Context\AuthContextStore;
use Semitexa\Core\Auth\AuthenticatableInterface;
use Semitexa\Core\Auth\AuthResult;
use Semitexa\Core\Tool\AsTool;
use Semitexa\Locale\Application\Service\I18n\TranslationCatalog;
use Semitexa\Locale\Context\LocaleContextStore;
use Semitexa\Os\Application\Service\OsConsoleAccess;
use Semitexa\Os\Application\Service\OsLanguages;
use Semitexa\Os\Application\Service\OsPreferences;
use Semitexa\Os\Application\Service\SetLocaleSkill;
use Semitexa\Platform\Settings\Domain\Contract\SettingsStoreInterface;
use Semitexa\Ssr\Application\Service\I18n\Translator;

/**
 * The console offers the languages it can speak on this site, and no other: the assistant offered
 * Polish and German to a site that had neither, and the refusal was a developer's sentence.
 */
final class OsLanguagesTest extends TestCase
{
    /** @var string[] */
    private array $supportedBefore = [];

    private string $localeBefore = '';

    /** @var array<string, mixed> the translator is one for the process: what others registered goes back */
    private array $translatorBefore = [];

    private ?AuthenticatableInterface $userBefore = null;

    private ?AuthResult $resultBefore = null;

    protected function setUp(): void
    {
        $this->supportedBefore = LocaleContextStore::getSupportedLocales();
        $this->localeBefore = LocaleContextStore::getLocale();
        $this->userBefore = AuthContextStore::getUser();
        $this->resultBefore = AuthContextStore::getResult();
        AuthContextStore::clear();
        $this->translatorBefore = (new \ReflectionClass(Translator::class))->getStaticProperties();
        Translator::reset();
        foreach (['en', 'uk'] as $locale) {
            /** @var array<string, string> $pack */
            $pack = json_decode((string) file_get_contents(\dirname(__DIR__, 3) . "/src/Application/View/locales/{$locale}.json"), true);
            Translator::getCatalog()->addMessages($locale, 'os', $pack);
        }
        LocaleContextStore::setLocale('en');
    }

    protected function tearDown(): void
    {
        Translator::reset();
        foreach ($this->translatorBefore as $property => $value) {
            (new \ReflectionProperty(Translator::class, $property))->setValue(null, $value);
        }
        LocaleContextStore::setSupportedLocales($this->supportedBefore);
        LocaleContextStore::setLocale($this->localeBefore);
        AuthContextStore::clear();
        if ($this->userBefore !== null) {
            AuthContextStore::setUser($this->userBefore);
        }
        if ($this->resultBefore !== null) {
            AuthContextStore::setResult($this->resultBefore);
        }
    }

    #[Test]
    public function a_language_is_available_when_the_site_supports_it_and_the_console_has_its_words(): void
    {
        LocaleContextStore::setSupportedLocales(['en', 'uk', 'de', 'pl']);
        self::assertSame(['en', 'uk'], OsLanguages::available(), 'no German or Polish pack');

        LocaleContextStore::setSupportedLocales(['uk']);
        self::assertSame(['uk'], OsLanguages::available(), 'an English pack does not make the site English');

        LocaleContextStore::setSupportedLocales(['en', 'de']);
        Translator::getCatalog()->addMessages('de', 'os', ['replies.locale.ask' => 'Welche Sprache: {{languages}}?']);
        self::assertSame(['en', 'de'], OsLanguages::available(), 'a project brings a language with its own pack');
        self::assertSame('English, Deutsch', OsLanguages::names());

        LocaleContextStore::setSupportedLocales(['en-gb', 'uk', 'pl']);
        self::assertSame(['en-gb', 'uk'], OsLanguages::available(), 'a regional code is spoken by its language');

        LocaleContextStore::setSupportedLocales(['en', 'pt-br']);
        Translator::getCatalog()->addMessages('pt-br', 'os', ['replies.locale.ask' => 'Qual idioma: {{languages}}?']);
        self::assertSame(['en'], OsLanguages::available(), 'its words are looked up as pt, and there are none');

        LocaleContextStore::setSupportedLocales(['pl', 'fr']);
        self::assertSame([], OsLanguages::available(), 'the packs are there, and none is for this site');
        self::assertSame('English', OsLanguages::names(), 'what it falls back to');
        (new \ReflectionProperty(Translator::class, 'catalog'))->setValue(null, new TranslationCatalog());
        self::assertSame(['pl', 'fr'], OsLanguages::available(), 'a process that loaded no pack knows nothing about them');
        Translator::getCatalog()->addMessages('uk', 'os', ['replies.locale.ask' => '{{languages}}?']);
        self::assertSame([], OsLanguages::available(), 'one pack is enough to know that they were loaded');
    }

    /** @return iterable<string, array{list<string>, string, string}> */
    public static function answers(): iterable
    {
        yield 'asked with no language' => [['en', 'uk', 'de'], '', 'Which language would you like: English, українська?'];
        yield 'one the site lists and the console lacks' => [['en', 'uk', 'de'], 'Deutsch', 'That language is not available here. I can speak: English, українська.'];
        yield 'one nobody has' => [['en', 'uk'], 'Klingon', 'That language is not available here. I can speak: English, українська.'];
        yield 'one language only' => [['en'], 'uk', 'This console speaks only English.'];
        yield 'one language only, just asked' => [['en'], '', 'This console speaks only English.'];
    }

    /** @param list<string> $supported */
    #[Test]
    #[DataProvider('answers')]
    public function the_skill_names_only_what_is_here_and_changes_nothing(array $supported, string $asked, string $answer): void
    {
        LocaleContextStore::setSupportedLocales($supported);
        $settings = $this->createMock(SettingsStoreInterface::class);
        $settings->expects(self::never())->method('set');

        self::assertSame($answer, self::skill($settings)->invoke(['locale' => $asked]));
    }

    /** @return iterable<string, array{0: list<string>, 1: string, 2: string, 3?: bool}> what the site lists, what is said, what is stored, whether only ext-intl knows the name */
    public static function saidSo(): iterable
    {
        yield 'a code in capitals' => [['EN', 'UK'], 'uk', 'UK'];
        yield 'the site writes the region' => [['en-GB', 'uk'], 'en-gb', 'en-GB'];
        yield 'and is asked for the language' => [['en-GB', 'uk'], 'English', 'en-GB'];
        yield 'or by its bare code' => [['en-gb', 'uk'], 'en', 'en-gb'];
        yield 'a region the site does not write' => [['en', 'uk'], 'uk_UA', 'uk'];
        yield 'in a phrase' => [['en', 'uk'], 'перейди на українську', 'uk'];
        yield 'a language of the project by its own name' => [['en', 'fr'], 'Français', 'fr', true];
        yield 'and by its English one' => [['en', 'fr'], 'French', 'fr', true];
        yield 'a name that holds the name of another' => [['no', 'nn'], 'nynorsk', 'nn'];
        yield 'the same in a phrase' => [['no', 'nn'], 'bytt til nynorsk', 'nn'];
        yield 'and the shorter one' => [['nn', 'no'], 'norsk', 'no', true];
    }

    /** @param list<string> $supported */
    #[Test]
    #[DataProvider('saidSo')]
    public function a_language_it_lists_is_one_it_switches_to(array $supported, string $asked, string $stored, bool $namedByIntl = false): void
    {
        if ($namedByIntl && !\extension_loaded('intl')) {
            $asked = $stored; // without it, a project's own language is asked for by its code
        }
        foreach (['fr', 'no', 'nn'] as $locale) {
            Translator::getCatalog()->addMessages($locale, 'os', ['replies.locale.ask' => '{{languages}}?']);
        }
        LocaleContextStore::setSupportedLocales($supported);
        $settings = $this->createMock(SettingsStoreInterface::class);
        $settings->expects(self::once())->method('set')->with(self::anything(), self::anything(), $stored);

        self::skill($settings)->invoke(['locale' => $asked]);
    }

    #[Test]
    public function the_skill_is_offered_only_where_there_is_a_choice(): void
    {
        $access = new OsConsoleAccess();
        LocaleContextStore::setSupportedLocales(['en', 'uk']);
        self::assertTrue($access->offers(self::entry()));

        LocaleContextStore::setSupportedLocales(['en', 'de']);
        self::assertFalse($access->offers(self::entry()));

        // The operator at their own machine, with no sign-in, is offered everything else.
        $manifest = new ScopedSkillManifest(new SkillManifest('test', 'now', [self::entry()]), ['web']);
        self::assertSame([], $access->narrowFor(SkillScope::unrestricted(), $manifest)->skills());
        LocaleContextStore::setSupportedLocales(['en', 'uk']);
        self::assertCount(1, $access->narrowFor(SkillScope::unrestricted(), $manifest)->skills());
    }

    /** The model reads these before anything else: a language named here is a language it promises. */
    #[Test]
    public function what_the_model_reads_about_the_skill_names_no_language_the_console_lacks(): void
    {
        $tool = (new \ReflectionClass(SetLocaleSkill::class))->getAttributes(AsTool::class)[0]->newInstance();
        $said = $tool->summary . $tool->useWhen . implode('', $tool->argumentHints);

        self::assertStringContainsString('English', $said);
        self::assertDoesNotMatchRegularExpression('/deutsch|german|polsk|polish|\b(de|pl|ru)\b/iu', $said);
    }

    private static function skill(SettingsStoreInterface $settings): SetLocaleSkill
    {
        $prefs = new OsPreferences();
        (new \ReflectionProperty($prefs, 'settings'))->setValue($prefs, $settings);
        $skill = new SetLocaleSkill();
        (new \ReflectionProperty($skill, 'prefs'))->setValue($skill, $prefs);

        return $skill;
    }

    private static function entry(): SkillEntry
    {
        return new SkillEntry(
            name: 'set-locale',
            sourceCommand: null,
            summary: 'Switch',
            useWhen: '',
            avoidWhen: '',
            riskLevel: AiRiskLevel::Low,
            confirmation: AiConfirmationMode::Never,
            supportsDryRun: false,
            argumentPolicy: AiArgumentPolicy::None,
            inputs: [],
            channels: ['web'],
            executionKind: AiExecutionKind::DirectCommand,
            skillClass: SetLocaleSkill::class,
        );
    }
}
