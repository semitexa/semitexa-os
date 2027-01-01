<?php

declare(strict_types=1);

namespace Semitexa\Os\Tests\Unit\Auth;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Auth\Context\AuthContextStore;
use Semitexa\Os\Application\Service\OsAdminSession;
use Semitexa\Os\Application\Service\OsPreferences;
use Semitexa\Platform\Settings\Domain\Contract\SettingsStoreInterface;
use Semitexa\Platform\User\Domain\Model\PlatformUser;
use Semitexa\Testing\Traits\BuildsContainerManagedObjects;

/**
 * The console greeted a signed-in person with an empty name.
 *
 * Not because nobody knew it — the identity that had just signed in was
 * carrying a display name the whole time. The name the console greets by is an
 * OS preference, the preference started empty, and nothing ever connected the
 * two.
 */
final class OsGreetsByAccountNameTest extends TestCase
{
    use BuildsContainerManagedObjects;

    private function user(string $displayName, string $email): PlatformUser
    {
        // Through the real constructor: a model reflected into shape breaks the
        // moment the class gains a typed property, which it since did.
        return new PlatformUser(
            id: 'u1',
            email: $email,
            passwordHash: 'x',
            displayName: $displayName,
        );
    }

    /**
     * The real OsAdminSession::introduce() over a real OsPreferences, with only
     * the settings store faked — that store is an interface, OsPreferences is
     * final, and a test that re-implemented the seeding would have passed with
     * the production code deleted. Nobody is signed in yet on the request, as when
     * it runs: a name kept for that request would be the site's.
     *
     * @param array<string, string> $names what is kept before: by the account's id, '' for the site
     * @return array<string, string> what is kept then
     */
    private function seed(PlatformUser $user, array $names = []): array
    {
        $store = $this->createStub(SettingsStoreInterface::class);
        $store->method('get')->willReturnCallback(static function (string $module, string $key) use (&$names): ?string {
            return $names[$key === 'user_name' ? '' : $key] ?? null;
        });
        $store->method('getForUser')->willReturnCallback(static function (string $module, string $key, string $account) use (&$names): ?string {
            return $key === 'user_name' ? $names[$account] ?? null : null;
        });
        $store->method('set')->willReturnCallback(static function (string $module, string $key, string $value) use (&$names): void {
            $names[''] = $value;
        });
        $store->method('setForUser')->willReturnCallback(static function (string $module, string $key, string $value, string $account) use (&$names): void {
            self::assertSame('user_name', $key);
            $names[$account] = $value;
        });

        $prefs = $this->createWithDependencies(OsPreferences::class, ['settings' => $store]);
        $session = $this->createWithDependencies(OsAdminSession::class, ['preferences' => $prefs]);
        $before = AuthContextStore::getUser();
        AuthContextStore::clear();
        try {
            (new \ReflectionMethod(OsAdminSession::class, 'introduce'))->invoke($session, $user, null);
        } finally {
            if ($before !== null) {
                AuthContextStore::setUser($before);
            }
        }

        return $names;
    }

    #[Test]
    public function a_signed_in_account_lends_the_console_its_display_name(): void
    {
        $this->assertSame(['u1' => 'Тарас'], $this->seed($this->user('Тарас', 'taras@example.com')));
    }

    /** The one kept for the site is another person's: it neither stands in for theirs nor is changed. */
    #[Test]
    public function the_name_somebody_left_for_the_site_does_not_leave_the_account_without_its_own(): void
    {
        $this->assertSame(['' => 'Оператор', 'u1' => 'Тарас'], $this->seed($this->user('Тарас', 'taras@example.com'), ['' => 'Оператор']));
    }

    #[Test]
    public function an_account_with_no_display_name_lends_its_email(): void
    {
        // getDisplayName() already falls back to the email, so the console has
        // something to say either way.
        $this->assertSame(['u1' => 'editor@example.com'], $this->seed($this->user('', 'editor@example.com')));
    }

    #[Test]
    public function a_name_the_person_chose_is_never_overwritten(): void
    {
        // set-user-name is how someone says what to call them. Re-applying the
        // account's name on every sign-in would quietly undo that on the next
        // visit.
        $this->assertSame(['u1' => 'Тарасику'], $this->seed($this->user('Тарас', 'taras@example.com'), ['u1' => 'Тарасику']));
    }

    #[Test]
    public function signing_in_survives_an_identity_with_no_name_at_all(): void
    {
        $this->assertSame([], $this->seed($this->user('', '')));
    }

    #[Test]
    public function sign_in_seeds_the_name(): void
    {
        // Pins the wiring itself: the seed runs from signIn(), not from some
        // screen that has to remember to ask.
        $source = file_get_contents((new \ReflectionClass(OsAdminSession::class))->getFileName());
        $this->assertIsString($source);
        $this->assertStringContainsString('$this->introduce($user, $keepHandle === null ? CurrentRequestStore::get() : null);', $source);
    }
}
