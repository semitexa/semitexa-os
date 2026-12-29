<?php

declare(strict_types=1);

namespace Semitexa\Os\Tests\Unit\Branding;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Auth\Context\AuthContextStore;
use Semitexa\Core\Auth\AuthenticatableInterface;
use Semitexa\Core\Auth\AuthResult;
use Semitexa\Locale\Context\LocaleContextStore;
use Semitexa\Os\Application\Console\Command\DesignSkinCommand;
use Semitexa\Os\Application\Console\Command\ResetSkinCommand;
use Semitexa\Os\Application\Service\SkinStore;
use Semitexa\Platform\Settings\Domain\Contract\SettingsStoreInterface;
use Semitexa\Platform\User\Auth\UserPrincipal;
use Semitexa\Platform\User\Domain\Enum\UserRole;
use Semitexa\Platform\User\Domain\Model\PlatformUser;
use Semitexa\Ssr\Application\Service\I18n\Translator;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * tk-os-reset-skin-names-the-wrong-look. A site may share a look, and a person who takes off their own skin wears that
 * one: they were told the default look was back. Both skin commands answered in English in every console.
 */
final class SkinCommandRepliesTest extends TestCase
{
    /** @var array<string, mixed> the translator is one for the process: what others registered goes back */
    private array $translatorBefore = [];

    /** @var array{string, string, array<string>} */
    private array $localesBefore = ['', '', []];

    private ?AuthenticatableInterface $userBefore = null;

    private ?AuthResult $resultBefore = null;

    /** @var \ArrayObject<string, mixed> what the settings hold */
    private \ArrayObject $kept;

    private bool $failsAfterTheReset = false;

    protected function setUp(): void
    {
        $this->translatorBefore = (new \ReflectionClass(Translator::class))->getStaticProperties();
        $this->localesBefore = [LocaleContextStore::getLocale(), LocaleContextStore::getFallbackLocale(), LocaleContextStore::getSupportedLocales()];
        [$this->userBefore, $this->resultBefore] = [AuthContextStore::getUser(), AuthContextStore::getResult()];
        Translator::setPackageLocaleDirs([]);
        Translator::reset();
        foreach (['en', 'uk'] as $language) {
            $pack = json_decode((string) file_get_contents(dirname(__DIR__, 3) . "/src/Application/View/locales/{$language}.json"), true, 8, JSON_THROW_ON_ERROR);
            self::assertIsArray($pack);
            /** @var array<string, string> $pack */
            Translator::getCatalog()->addMessages($language, 'os', $pack);
        }
        LocaleContextStore::setFallbackLocale('en');
        LocaleContextStore::setSupportedLocales(['en', 'uk']);
        $this->kept = new \ArrayObject();
        AuthContextStore::clear();
        AuthContextStore::setUser(new UserPrincipal(new PlatformUser(id: 'maria', email: 'maria@example.test', passwordHash: 'x', tenantId: 'museum', role: UserRole::Member)));
    }

    protected function tearDown(): void
    {
        Translator::reset();
        foreach ($this->translatorBefore as $property => $value) {
            (new \ReflectionProperty(Translator::class, $property))->setValue(null, $value);
        }
        LocaleContextStore::setLocale($this->localesBefore[0]);
        LocaleContextStore::setFallbackLocale($this->localesBefore[1]);
        LocaleContextStore::setSupportedLocales($this->localesBefore[2]);
        AuthContextStore::clear();
        $this->userBefore === null || AuthContextStore::setUser($this->userBefore);
        $this->resultBefore === null || AuthContextStore::setResult($this->resultBefore);
    }

    /** @return iterable<string, array{string, bool, string}> */
    public static function resets(): iterable
    {
        yield 'no look of the site' => ['en', false, 'Done — back to the default look.'];
        yield 'the site shares one' => ['en', true, 'Done — you have the site’s look now, the one it shares with everyone.'];
        yield 'no look of the site, in Ukrainian' => ['uk', false, 'Готово, вигляд знову стандартний.'];
        yield 'the site shares one, in Ukrainian' => ['uk', true, 'Готово, тепер у вас вигляд сайту, спільний для всіх.'];
    }

    #[Test]
    #[DataProvider('resets')]
    public function a_reset_names_the_look_the_person_has_then(string $language, bool $shared, string $said): void
    {
        LocaleContextStore::setLocale($language);
        $skin = $this->skin();
        $skin->set(['--accent' => '#c2853d'], [], 'Sand');
        if ($shared) {
            $this->kept['os/site_skin'] = (string) json_encode(['dark' => ['--accent' => '#0a7ea4'], 'light' => [], 'label' => '']);
        }

        self::assertSame($said, $this->answer(new ResetSkinCommand(), $skin));
        self::assertSame($shared ? ":root{\n  --accent: #0a7ea4;\n}\n" : '', $skin->css(), 'and that is what the shell shows');
    }

    /** The settings fail between the reset and the question of what shows now: the reset is kept, and is no failure. */
    #[Test]
    #[DataProvider('unread')]
    public function a_look_that_cannot_be_read_does_not_undo_the_reset(string $language, string $said): void
    {
        LocaleContextStore::setLocale($language);
        $skin = $this->skin();
        $skin->set(['--accent' => '#c2853d'], [], 'Sand');
        $this->failsAfterTheReset = true;

        self::assertSame($said, $this->answer(new ResetSkinCommand(), $skin));
        self::assertSame('', $this->kept['os/skin@maria']);
    }

    /** @return iterable<string, array{string, string}> */
    public static function unread(): iterable
    {
        yield 'in English' => ['en', 'Done — your own skin is off.'];
        yield 'in Ukrainian' => ['uk', 'Готово, ваше оформлення знято.'];
    }

    /** With no account the skin is the console's own, and a site's look left there shows to nobody. */
    #[Test]
    public function with_no_account_the_default_look_is_back(): void
    {
        LocaleContextStore::setLocale('en');
        AuthContextStore::clear();
        $this->kept['os/site_skin'] = (string) json_encode(['dark' => ['--accent' => '#0a7ea4'], 'light' => [], 'label' => '']);

        self::assertSame('Done — back to the default look.', $this->answer(new ResetSkinCommand(), $this->skin()));
    }

    #[Test]
    public function a_new_skin_is_told_of_in_the_consoles_language(): void
    {
        LocaleContextStore::setLocale('uk');
        $skin = $this->skin();

        self::assertSame(
            'Готово, оформлення за описом: «#0a7ea4». Щоб прибрати його, скажіть: «скинь оформлення».',
            $this->answer(new DesignSkinCommand(), $skin, ['--hex' => '#0a7ea4']),
        );
        self::assertStringContainsString('--accent: ', $skin->css());
        self::assertSame('Опишіть бажане оформлення, наприклад: «вечір біля моря на Сицилії».', $this->answer(new DesignSkinCommand(), $skin));

        LocaleContextStore::setLocale('en');
        self::assertSame(
            'Reskinned the interface to match "#0a7ea4". Say "reset the theme" to go back.',
            $this->answer(new DesignSkinCommand(), $skin, ['--hex' => '#0a7ea4']),
        );
    }

    /** @param array<string, string> $options */
    private function answer(ResetSkinCommand|DesignSkinCommand $command, SkinStore $skin, array $options = []): string
    {
        (new \ReflectionProperty($command, 'skin'))->setValue($command, $skin);
        $output = new BufferedOutput();
        self::assertSame(Command::SUCCESS, $command->run(new ArrayInput($options), $output));

        return trim($output->fetch());
    }

    private function skin(): SkinStore
    {
        $settings = $this->createStub(SettingsStoreInterface::class);
        $settings->method('get')->willReturnCallback(fn (string $module, string $key): mixed => $this->kept["{$module}/{$key}"] ?? null);
        $settings->method('set')->willReturnCallback(function (string $module, string $key, mixed $value): void {
            $this->kept["{$module}/{$key}"] = $value;
        });
        $settings->method('getForUser')->willReturnCallback(function (string $module, string $key, string $user): mixed {
            $mine = $this->kept["{$module}/{$key}@{$user}"] ?? null;

            return $this->failsAfterTheReset && $mine === '' ? throw new \RuntimeException('the database went away') : $mine;
        });
        $settings->method('setForUser')->willReturnCallback(function (string $module, string $key, mixed $value, string $user): void {
            $this->kept["{$module}/{$key}@{$user}"] = $value;
        });
        $skin = new SkinStore();
        (new \ReflectionProperty(SkinStore::class, 'settings'))->setValue($skin, $settings);

        return $skin;
    }
}
