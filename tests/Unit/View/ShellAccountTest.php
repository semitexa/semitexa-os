<?php

declare(strict_types=1);

namespace Semitexa\Os\Tests\Unit\View;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Semitexa\Os\Application\Resource\Response\OsShellResource;
use Semitexa\Os\Application\Service\OsAuthPolicy;
use Semitexa\Os\Domain\Enum\WindowMode;
use Semitexa\Platform\User\Auth\UserPrincipal;
use Semitexa\Platform\User\Domain\Enum\UserRole;
use Semitexa\Platform\User\Domain\Model\PlatformUser;
use Semitexa\Platform\User\Domain\Model\UserAct;

/** The desktop had no way to sign out: another account took clearing the cookies (tk-os-has-a-visible-sign-out). */
final class ShellAccountTest extends TestCase
{
    #[Test]
    #[TestWith([UserRole::Owner])]
    #[TestWith([UserRole::Editor])]
    #[TestWith([UserRole::Member])]
    public function everybody_who_is_signed_in_is_told_as_whom_and_where_the_way_out_is(UserRole $role): void
    {
        self::assertSame(['as' => 'olena@example.test', 'out' => '/leave'], self::signedIn(new UserPrincipal(self::user($role))));
    }

    #[Test]
    public function a_console_that_asks_for_no_sign_in_has_nobody_to_sign_out(): void
    {
        self::assertNull(self::signedIn(null, WindowMode::Os));
        self::assertNull(self::signedIn(new UserPrincipal(self::user(UserRole::Owner)), WindowMode::Os), 'nor one signed in from before');
    }

    /** Signing out there is leaving that account, and the bar over the desktop has a button of its own for it. */
    #[Test]
    public function while_an_owner_acts_as_a_user_the_bar_has_the_way_out(): void
    {
        $now = new \DateTimeImmutable('2026-12-29 12:00');
        $act = new UserAct('act', 'boss', 'olena', 'clinic', 'a call', $now, $now->modify('+1 hour'));

        self::assertNull(self::signedIn(new UserPrincipal(self::user(UserRole::Member), $act)));
    }

    /** @return array<string, string>|null */
    private static function signedIn(?UserPrincipal $principal, WindowMode $mode = WindowMode::Web): ?array
    {
        $policy = new OsAuthPolicy();
        (new \ReflectionProperty($policy, 'windowMode'))->setValue($policy, $mode);
        (new \ReflectionProperty($policy, 'logoutPath'))->setValue($policy, '/leave');
        $context = (new OsShellResource())->withSignedIn($principal, $policy)->getRenderContext();
        self::assertArrayHasKey('signedIn', $context);
        /** @var array<string, string>|null $signedIn */
        $signedIn = $context['signedIn'];

        return $signedIn;
    }

    private static function user(UserRole $role): PlatformUser
    {
        return new PlatformUser(id: 'olena', email: 'olena@example.test', passwordHash: 'x', displayName: 'Olena', tenantId: 'clinic', role: $role);
    }
}
