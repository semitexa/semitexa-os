<?php

declare(strict_types=1);

namespace Semitexa\Os\Tests\Unit\Service;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Auth\Context\AuthContextStore;
use Semitexa\Core\Auth\AuthResult;
use Semitexa\Locale\Context\LocaleContextStore;
use Semitexa\Core\Auth\AuthenticatableInterface;
use Semitexa\Os\Application\Service\InputLayoutStore;
use Semitexa\Os\Application\Service\OsPreferences;
use Semitexa\Os\Application\Service\SkinStore;
use Semitexa\Os\Auth\OsDesktopPrincipal;
use Semitexa\Platform\Settings\Domain\Contract\SettingsStoreInterface;
use Semitexa\Platform\User\Auth\UserPrincipal;
use Semitexa\Platform\User\Domain\Enum\UserRole;
use Semitexa\Platform\User\Domain\Model\PlatformUser;

/**
 * Each person's preferences are their own (tk-os-console-private-per-user):
 * how they are called, theme, language, time zone, leisure apps. The site's
 * value, what everyone shared before, is the default; the assistant's name
 * stays the site's.
 */
final class OsPrivatePreferencesTest extends TestCase
{
    private ?AuthenticatableInterface $userBefore = null;

    private ?AuthResult $resultBefore = null;

    /** @var string[] */
    private array $localesBefore = [];

    protected function setUp(): void
    {
        $this->userBefore = AuthContextStore::getUser();
        $this->resultBefore = AuthContextStore::getResult();
        $this->localesBefore = LocaleContextStore::getSupportedLocales();
        // The language tests must not hang on the install's LOCALE_SUPPORTED.
        LocaleContextStore::setSupportedLocales(['en', 'uk']);
    }

    protected function tearDown(): void
    {
        AuthContextStore::clear();
        if ($this->userBefore !== null) {
            AuthContextStore::setUser($this->userBefore);
        }
        if ($this->resultBefore !== null) {
            AuthContextStore::setResult($this->resultBefore);
        }
        LocaleContextStore::setSupportedLocales($this->localesBefore);
    }

    #[Test]
    public function what_one_person_sets_the_other_does_not_see(): void
    {
        $prefs = self::prefs($settings = self::settings());

        $this->signIn('anna');
        $prefs->setUserName('Anna');
        $prefs->setThemeMode('dark');
        $prefs->setChillApp('music', 'Radio');
        $prefs->setTimezone('Europe/Rome');

        $this->signIn('bohdan');
        $mine = $prefs->all();
        self::assertSame('', $mine['user_name']);
        self::assertSame('auto', $mine['theme_mode']);
        self::assertSame([], $mine['chill_apps']);
        self::assertSame('Europe/Kyiv', $mine['timezone']);

        $this->signIn('anna');
        $hers = $prefs->all();
        self::assertSame('Anna', $hers['user_name']);
        self::assertSame('dark', $hers['theme_mode']);
        self::assertSame(['music' => 'Radio'], $hers['chill_apps']);
        self::assertSame('Europe/Rome', $hers['timezone']);

        self::assertNull($settings->get('os', 'theme_mode'), 'the site value is untouched');
    }

    /** What the site shared before stays the owner's and the admins' default; an editor or a member does not see it. */
    #[Test]
    public function the_shared_values_set_before_stay_with_the_owner_and_admins(): void
    {
        $settings = self::settings();
        $settings->set('os', 'theme_mode', 'light');
        $settings->set('os', 'user_name', 'Operator');
        $prefs = self::prefs($settings);

        $this->signIn('olena', UserRole::Admin);
        self::assertSame('light', $prefs->themeMode());
        self::assertSame('Operator', $prefs->userName());
        $prefs->setThemeMode('dark');
        self::assertSame('dark', $prefs->themeMode());
        $this->signIn('oksana', UserRole::Owner);
        self::assertSame('light', $prefs->themeMode(), 'still the site value for the owner');

        foreach ([UserRole::Editor, UserRole::Member] as $role) {
            $this->signIn('anna', $role);
            self::assertSame('', $prefs->userName(), $role->value . ' is not greeted by the operator\'s name');
            self::assertSame('auto', $prefs->themeMode());
        }
    }

    #[Test]
    public function the_assistant_s_name_stays_the_site_s(): void
    {
        $prefs = self::prefs(self::settings());
        $this->signIn('anna');
        $prefs->setAssistantName('Mira');

        $this->signIn('bohdan');
        self::assertSame('Mira', $prefs->assistantName());
    }

    #[Test]
    public function with_nobody_signed_in_the_site_s_value_is_read_and_written(): void
    {
        $settings = self::settings();
        $prefs = self::prefs($settings);
        AuthContextStore::clear();
        $prefs->setThemeMode('dark');

        self::assertSame('dark', $settings->get('os', 'theme_mode'));
        self::assertSame('dark', $prefs->themeMode());
    }

    /**
     * A desktop whose sign-in is off presents its own principal on protected
     * routes and nobody on the public shell: both read and write the site's
     * value, so what is set on one shows on the other.
     */
    #[Test]
    public function a_principal_that_is_no_account_reads_and_writes_the_site_s_value(): void
    {
        $settings = self::settings();
        $prefs = self::prefs($settings);

        AuthContextStore::setUser(new OsDesktopPrincipal());
        $prefs->setUserName('Taras');
        $prefs->setThemeMode('dark');
        AuthContextStore::clear();
        self::assertSame('Taras', $prefs->userName());
        self::assertSame('dark', $prefs->themeMode());
        self::assertNull($settings->getForUser('os', 'theme_mode', 'os-desktop'));
    }

    /** An owner or admin who clears a value (a language that follows the request) keeps it cleared. */
    #[Test]
    public function a_cleared_value_does_not_fall_back_to_the_site_s(): void
    {
        $settings = self::settings();
        $settings->set('os', 'locale', 'uk');
        $prefs = self::prefs($settings);

        $this->signIn('olena', UserRole::Admin);
        self::assertSame('uk', $prefs->locale());
        $prefs->setLocale('');
        self::assertSame('', $prefs->locale());
    }

    /** The skin and the keyboard layouts are a person's own, as the other preferences. */
    #[Test]
    public function the_skin_and_keyboard_layouts_are_a_person_s_own(): void
    {
        $settings = self::settings();
        $skin = new SkinStore();
        (new \ReflectionProperty($skin, 'settings'))->setValue($skin, $settings);
        $layouts = new InputLayoutStore();
        (new \ReflectionProperty($layouts, 'settings'))->setValue($layouts, $settings);

        $this->signIn('anna');
        $skin->set(['--accent' => '#ff0066'], [], 'Rose');
        $layouts->add('uk');

        $this->signIn('bohdan');
        self::assertSame('', $skin->label());
        self::assertSame(['en'], $layouts->enabledCodes(), 'only the fallback, none of anna\'s');

        $this->signIn('anna');
        self::assertSame('Rose', $skin->label());
        self::assertSame(['en', 'uk'], $layouts->enabledCodes());
    }

    /** Review, os#70: an admin's own record from before the keys were split wins over the site's split keys. */
    #[Test]
    public function an_admin_s_own_earlier_layout_choice_wins_over_the_site_s(): void
    {
        $settings = self::settings();
        $layouts = new InputLayoutStore();
        (new \ReflectionProperty($layouts, 'settings'))->setValue($layouts, $settings);
        $settings->set('os', 'input_layouts', (string) json_encode(['layouts' => ['en', 'uk'], 'active' => 'en', 'hotkey' => ['modifiers' => ['alt', 'shift'], 'key' => null]]));
        $settings->set('os', 'input_layout_active', 'en');
        $settings->set('os', 'input_layout_hotkey', (string) json_encode(['modifiers' => ['alt', 'shift'], 'key' => null]));
        $settings->setForUser('os', 'input_layouts', (string) json_encode(['layouts' => ['en', 'uk'], 'active' => 'uk', 'hotkey' => ['modifiers' => ['ctrl'], 'key' => 'Space']]), 'ada');

        $this->signIn('ada', UserRole::Admin);

        self::assertSame('uk', $layouts->activeCode());
        self::assertSame('Ctrl+Space', $layouts->hotkey()->label());
    }

    /** Review, os#70: an admin who chooses a layout on the site's list keeps it when the site's list changes later. */
    #[Test]
    public function an_admin_s_choice_on_the_site_s_list_survives_the_site_s_edits(): void
    {
        $settings = self::settings();
        $layouts = new InputLayoutStore();
        (new \ReflectionProperty($layouts, 'settings'))->setValue($layouts, $settings);
        $layouts->add('uk'); // the desktop, no account: the site's list

        $this->signIn('ada', UserRole::Admin);
        $layouts->setActive('uk');
        AuthContextStore::clear();
        $layouts->remove('uk'); // the site's
        $this->signIn('ada', UserRole::Admin);

        self::assertSame(['en', 'uk'], $layouts->enabledCodes());
        self::assertSame('uk', $layouts->activeCode());
    }

    private function signIn(string $id, UserRole $role = UserRole::Editor): void
    {
        AuthContextStore::setUser(new UserPrincipal(new PlatformUser(id: $id, email: $id . '@example.test', passwordHash: 'x', tenantId: $role === UserRole::Owner ? '' : 'museum', role: $role)));
    }

    private static function prefs(SettingsStoreInterface $settings): OsPreferences
    {
        $prefs = new OsPreferences();
        (new \ReflectionProperty($prefs, 'settings'))->setValue($prefs, $settings);

        return $prefs;
    }

    private static function settings(): SettingsStoreInterface
    {
        return new class implements SettingsStoreInterface {
            /** @var array<string, mixed> */
            private array $data = [];

            public function get(string $moduleKey, string $key): mixed
            {
                return $this->data["{$moduleKey}/{$key}"] ?? null;
            }

            public function getForUser(string $moduleKey, string $key, string $userId): mixed
            {
                return $this->data["{$moduleKey}/{$key}@{$userId}"] ?? null;
            }

            public function set(string $moduleKey, string $key, mixed $value): void
            {
                $this->data["{$moduleKey}/{$key}"] = $value;
            }

            public function setForUser(string $moduleKey, string $key, mixed $value, string $userId): void
            {
                $this->data["{$moduleKey}/{$key}@{$userId}"] = $value;
            }

            public function claim(string $moduleKey, string $key, mixed $expected, mixed $next): bool
            {
                return false;
            }

            /** @return array<string, mixed> */
            public function getAll(string $moduleKey): array
            {
                return [];
            }

            /** @return array<string, mixed> */
            public function getAllForUser(string $moduleKey, string $userId): array
            {
                return [];
            }

            public function remove(string $moduleKey, string $key): void
            {
            }

            public function removeForUser(string $moduleKey, string $key, string $userId): void
            {
            }

            public function has(string $moduleKey, string $key): bool
            {
                return false;
            }

            public function hasForUser(string $moduleKey, string $key, string $userId): bool
            {
                return false;
            }
        };
    }
}
