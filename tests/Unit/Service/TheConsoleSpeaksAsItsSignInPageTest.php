<?php

declare(strict_types=1);

namespace Semitexa\Os\Tests\Unit\Service;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Auth\Context\AuthContextStore;
use Semitexa\Core\Lifecycle\CurrentRequestStore;
use Semitexa\Core\Request;
use Semitexa\Core\Session\SessionInterface;
use Semitexa\Locale\Context\LocaleContextStore;
use Semitexa\Os\Application\Payload\Session\OsAdminSessionSegment;
use Semitexa\Os\Application\Service\OsAdminSession;
use Semitexa\Os\Application\Service\OsPreferences;
use Semitexa\Platform\Settings\Domain\Contract\SettingsStoreInterface;
use Semitexa\Platform\User\Auth\UserPrincipal;
use Semitexa\Platform\User\Domain\Enum\UserRole;
use Semitexa\Platform\User\Domain\Model\PlatformUser;
use Semitexa\Testing\Traits\BuildsContainerManagedObjects;

/**
 * Whoever signed in at /uk/os/login got a desktop in Ukrainian and every window in the site's default language: no window
 * has a language in its address (tk-os-console-two-languages-under-a-prefix).
 */
final class TheConsoleSpeaksAsItsSignInPageTest extends TestCase
{
    use BuildsContainerManagedObjects;

    /** @var array<string, mixed> by "account/key", the site's own under "/key" */
    private array $kept = [];

    /** @var array<string, mixed> */
    private array $locales = [];

    protected function setUp(): void
    {
        $this->locales = new \ReflectionClass(LocaleContextStore::class)->getStaticProperties();
        LocaleContextStore::setSupportedLocales(['en', 'uk']);
        LocaleContextStore::setDefaultLocale('en');
        LocaleContextStore::setUrlPrefixEnabled(true);
    }

    protected function tearDown(): void
    {
        CurrentRequestStore::clear();
        AuthContextStore::clear();
        foreach ($this->locales as $property => $value) {
            new \ReflectionProperty(LocaleContextStore::class, $property)->setValue(null, $value);
        }
    }

    /** @return iterable<string, array{string, string, array<string, mixed>, UserRole, string}> */
    public static function signIns(): iterable
    {
        yield 'the language of the address' => ['/uk/os/login', 'en', [], UserRole::Member, 'uk'];
        yield 'no language there, and a browser that asks for one' => ['/os/login', 'uk', [], UserRole::Member, 'uk'];
        yield 'the default one' => ['/os/login', 'en', [], UserRole::Member, 'en'];
        yield 'what the person picked before stays' => ['/uk/os/login', 'uk', ['ada/locale' => 'en'], UserRole::Member, 'en'];
        yield 'what the site was given before is its admins\'' => ['/uk/os/login', 'uk', ['/locale' => 'en'], UserRole::Admin, 'en'];
        yield 'and nobody else\'s' => ['/uk/os/login', 'uk', ['/locale' => 'en'], UserRole::Member, 'uk'];
    }

    /** @param array<string, mixed> $kept */
    #[Test]
    #[DataProvider('signIns')]
    public function the_windows_speak_the_language_of_the_page_they_signed_in_on(string $path, string $browser, array $kept, UserRole $role, string $spoken): void
    {
        $this->kept = $kept;
        $ada = self::ada($role);
        LocaleContextStore::setLocale(str_starts_with($path, '/uk/') ? 'uk' : 'en');
        $this->preferences()->introduce($ada, new Request('POST', $path, ['Accept-Language' => $browser], [], [], ['request_uri' => $path], []));

        AuthContextStore::setUser(new UserPrincipal($ada));
        LocaleContextStore::setLocale('en'); // /os/app/notes names none

        self::assertSame($spoken, $this->preferences()->language());
    }

    /** They let it follow the request again, and the next sign-in does not take that back. */
    #[Test]
    public function a_choice_that_was_cleared_stays_cleared(): void
    {
        $this->kept = ['ada/locale' => ''];
        LocaleContextStore::setLocale('uk');
        $this->preferences()->introduce(self::ada(UserRole::Member), new Request('POST', '/uk/os/login', [], [], [], [], []));

        self::assertSame('', $this->kept['ada/locale']);
    }

    /** The operator pinned the console to one language: nothing is kept that would outlive the pin. */
    #[Test]
    public function a_pinned_console_keeps_nobody_s_language(): void
    {
        LocaleContextStore::setLocale('uk');
        $this->preferences('en')->introduce(self::ada(UserRole::Member), new Request('POST', '/uk/os/login', [], [], [], [], []));

        self::assertSame(['Ada'], array_values($this->kept), 'the name alone');
    }

    /** The page of Settings has no language in its address: what the browser asks for was not picked there. */
    #[Test]
    public function a_password_change_picks_no_language(): void
    {
        CurrentRequestStore::set(new Request('POST', '/os/password', ['Accept-Language' => 'uk'], [], [], ['request_uri' => '/os/password'], []));
        $sessions = $this->createWithDependencies(OsAdminSession::class, ['preferences' => $this->preferences()]);

        $sessions->signIn($this->session(new OsAdminSessionSegment()), self::ada(UserRole::Member), 'Firefox', 'its-row');
        self::assertSame(['ada/user_name' => 'Ada'], $this->kept);

        $sessions->signIn($this->session(new OsAdminSessionSegment()), self::ada(UserRole::Member), 'Firefox');
        self::assertSame(['ada/user_name' => 'Ada', 'ada/locale' => 'uk'], $this->kept, 'a sign-in does');
    }

    #[Test]
    public function settings_that_cannot_be_written_keep_nobody_out(): void
    {
        $store = $this->createStub(SettingsStoreInterface::class);
        $store->method('getForUser')->willThrowException(new \RuntimeException('the database is away'));
        $preferences = $this->createWithDependencies(OsPreferences::class, ['settings' => $store, 'localeOverride' => '']);
        $segment = new OsAdminSessionSegment();

        $this->createWithDependencies(OsAdminSession::class, ['preferences' => $preferences])->signIn($this->session($segment), self::ada(UserRole::Member));

        self::assertSame('ada', $segment->getUserId());
    }

    private function session(OsAdminSessionSegment $segment): SessionInterface
    {
        $session = $this->createStub(SessionInterface::class);
        $session->method('getPayload')->willReturn($segment);

        return $session;
    }

    private static function ada(UserRole $role): PlatformUser
    {
        return new PlatformUser(id: 'ada', email: 'ada@clinic.test', passwordHash: 'x', displayName: 'Ada', role: $role);
    }

    private function preferences(string $pinned = ''): OsPreferences
    {
        $store = $this->createStub(SettingsStoreInterface::class);
        $store->method('get')->willReturnCallback(fn (string $module, string $key): mixed => $this->kept["/{$key}"] ?? null);
        $store->method('getForUser')->willReturnCallback(fn (string $module, string $key, string $account): mixed => $this->kept["{$account}/{$key}"] ?? null);
        $store->method('setForUser')->willReturnCallback(function (string $module, string $key, mixed $value, string $account): void { $this->kept["{$account}/{$key}"] = $value; });

        return $this->createWithDependencies(OsPreferences::class, ['settings' => $store, 'localeOverride' => $pinned]);
    }
}
