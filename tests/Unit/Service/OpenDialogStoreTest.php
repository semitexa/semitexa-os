<?php

declare(strict_types=1);

namespace Semitexa\Os\Tests\Unit\Service;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Auth\Context\AuthContextStore;
use Semitexa\Core\Auth\AuthenticatableInterface;
use Semitexa\Core\Auth\AuthResult;
use Semitexa\Os\Application\Service\OpenDialogStore;
use Semitexa\Platform\Settings\Domain\Contract\PersonalSettingClaimsInterface;
use Semitexa\Platform\Settings\Domain\Contract\SettingsStoreInterface;
use Semitexa\Platform\User\Auth\UserPrincipal;
use Semitexa\Platform\User\Domain\Enum\UserRole;
use Semitexa\Platform\User\Domain\Model\PlatformUser;
use Semitexa\Testing\Traits\BuildsContainerManagedObjects;

/** Review, os#72: two requests that change the windows at once, where the later write dropped the earlier one's change. */
final class OpenDialogStoreTest extends TestCase
{
    use BuildsContainerManagedObjects;

    /** @var array<string, mixed> account => value; '' is the site's */
    private array $values = [];

    /** What another request does between this one's read and its write. */
    private ?\Closure $meanwhile = null;

    private ?AuthenticatableInterface $userBefore = null;
    private ?AuthResult $resultBefore = null;

    protected function setUp(): void
    {
        $this->userBefore = AuthContextStore::getUser();
        $this->resultBefore = AuthContextStore::getResult();
        AuthContextStore::clear();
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
    }

    /** @return iterable<string, array{?string}> */
    public static function people(): iterable
    {
        yield 'signed in' => ['a1'];
        yield 'nobody, on a desktop' => [null];
    }

    #[Test]
    #[DataProvider('people')]
    public function both_of_two_windows_opened_at_once_stay(?string $account): void
    {
        $store = $this->store($account);
        $store->open('Notes', 'Notes', null, '/os/app/notes');
        $this->meanwhile = static fn () => $store->open('Files', 'Files', null, '/os/app/files');
        $store->open('Calendar', 'Calendar', null, '/os/app/calendar');

        self::assertSame([['Notes', 1], ['Files', 2], ['Calendar', 3]], array_map(static fn (array $d): array => [$d['skill'], $d['order']], $store->list()));
    }

    #[Test]
    #[DataProvider('people')]
    public function a_window_closed_while_another_is_minimized_stays_closed(?string $account): void
    {
        $store = $this->store($account);
        $notes = $store->open('Notes', 'Notes', null, '/os/app/notes')['id'];
        $files = $store->open('Files', 'Files', null, '/os/app/files')['id'];
        $this->meanwhile = static fn () => $store->close($notes);
        self::assertSame('minimized', $store->setState($files, 'minimized')['state'] ?? null);
        self::assertSame([[$files, 'minimized']], array_map(static fn (array $d): array => [$d['id'], $d['state']], $store->list()));

        $this->meanwhile = static fn () => $store->close($files);
        self::assertNull($store->setState($files, 'normal'), 'it was closed first');
        self::assertSame([], $store->list());
    }

    #[Test]
    #[DataProvider('people')]
    public function the_last_free_place_goes_to_one_of_two_links_and_no_window_goes_for_the_other(?string $account): void
    {
        $store = $this->store($account);
        $parent = $store->open('Users', 'Users', null, '/os/app/users')['id'];
        for ($i = 2; $i < OpenDialogStore::MAX_DIALOGS; $i++) {
            $store->open('Notes', 'Notes', null, '/os/app/notes');
        }
        $first = null;
        $this->meanwhile = static function () use ($store, $parent, &$first): void {
            $first = $store->openFrom($parent, 'Users', 'First', null, '/os/app/users?ref=1');
        };

        self::assertSame('Too many windows are open.', $store->openFrom($parent, 'Users', 'Second', null, '/os/app/users?ref=2'));
        self::assertIsArray($first);
        $open = $store->list();
        self::assertSame([24, $parent, $first['id']], [count($open), $open[0]['id'], $open[23]['id']]);
    }

    #[Test]
    #[DataProvider('people')]
    public function a_link_opens_nothing_once_its_window_is_closed_meanwhile(?string $account): void
    {
        $store = $this->store($account);
        $parent = $store->open('Users', 'Users', null, '/os/app/users')['id'];
        $this->meanwhile = static fn () => $store->close($parent);

        self::assertSame('The window this was opened from is closed.', $store->openFrom($parent, 'Users', 'Mia', null, '/os/app/users?ref=1'));
        self::assertSame([], $store->list());
    }

    /** The tenth try wrote over whoever had won, and both said they were done. */
    #[Test]
    #[DataProvider('people')]
    public function a_change_that_keeps_losing_writes_nothing_and_says_so(?string $account): void
    {
        $store = $this->store($account);
        $store->open('Notes', 'Notes', null, '/os/app/notes');
        $opened = 0;
        $again = function () use (&$again, &$opened): void {
            $key = array_key_first($this->values);
            $this->values[$key] = json_encode(['dialogs' => [], 'by' => ++$opened]);
            $this->meanwhile = $again;
        };
        $this->meanwhile = $again;
        try {
            $store->open('Files', 'Files', null, '/os/app/files');
            self::fail('it said it was done');
        } catch (\RuntimeException $e) {
            self::assertSame('The open windows kept changing; nothing was written.', $e->getMessage());
        }
        self::assertSame([10, ['{"dialogs":[],"by":10}']], [$opened, array_values($this->values)]);
    }

    private function store(?string $account): OpenDialogStore
    {
        if ($account !== null) {
            AuthContextStore::setUser(new UserPrincipal(new PlatformUser(id: $account, email: 'a@example.test', passwordHash: 'x', tenantId: 'museum', role: UserRole::Admin)));
        }
        $read = function (string $account): mixed {
            $value = $this->values[$account] ?? null;
            $meanwhile = $this->meanwhile;
            $this->meanwhile = null;
            if ($meanwhile !== null) {
                $meanwhile();
            }

            return $value;
        };
        $write = function (string $account, mixed $value): void { $this->values[$account] = $value; };
        $claim = function (string $account, mixed $expected, mixed $next): bool {
            if (($this->values[$account] ?? null) !== $expected) {
                return false;
            }
            $this->values[$account] = $next;

            return true;
        };
        $settings = $this->createMock(SettingsStoreInterface::class);
        $settings->method('get')->willReturnCallback(static fn (): mixed => $read(''));
        $settings->method('getForUser')->willReturnCallback(static fn (string $module, string $key, string $user): mixed => $read($user));
        $settings->method('set')->willReturnCallback(static fn (string $module, string $key, mixed $value) => $write('', $value));
        $settings->method('setForUser')->willReturnCallback(static fn (string $module, string $key, mixed $value, string $user) => $write($user, $value));
        $settings->method('claim')->willReturnCallback(static fn (string $module, string $key, mixed $expected, mixed $next): bool => $claim('', $expected, $next));
        $claims = $this->createMock(PersonalSettingClaimsInterface::class);
        $claims->method('claimForUser')->willReturnCallback(static fn (string $module, string $key, mixed $expected, mixed $next, string $user): bool => $claim($user, $expected, $next));

        return $this->createWithDependencies(OpenDialogStore::class, ['settings' => $settings, 'claims' => $claims]);
    }
}
