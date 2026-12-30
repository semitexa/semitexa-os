<?php

declare(strict_types=1);

namespace Semitexa\Os\Tests\Unit\Auth;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Auth\Context\AuthContextStore;
use Semitexa\Core\Auth\AuthenticatableInterface;
use Semitexa\Core\Pipeline\Exception\AuthenticationRequiredException;
use Semitexa\Core\Pipeline\RequestPipelineContext;
use Semitexa\Core\Request;
use Semitexa\Os\Application\Service\OsPersonalSetting;
use Semitexa\Os\Domain\Contract\OsMemberSurfaceInterface;
use Semitexa\Os\Pipeline\OsDesktopOfAnother;
use Semitexa\Platform\User\Auth\UserPrincipal;
use Semitexa\Platform\User\Domain\Enum\UserRole;
use Semitexa\Platform\User\Domain\Model\PlatformUser;

/** tk-os-desktop-in-another-tab-goes-on-as-somebody-else */
final class OsDesktopOfAnotherTest extends TestCase
{
    private ?AuthenticatableInterface $before;

    protected function setUp(): void
    {
        $this->before = AuthContextStore::getUser();
    }

    protected function tearDown(): void
    {
        AuthContextStore::setUser($this->before);
    }

    #[Test]
    public function what_the_desktop_of_somebody_else_sends_is_not_done_as_the_one_signed_in_now(): void
    {
        $this->signIn('anna');
        $annas = OsPersonalSetting::mark(OsPersonalSetting::DESKTOP);
        self::assertTrue($this->letsIn($annas), 'her own');
        self::assertTrue($this->letsIn(null), 'a window, a grid, a call by hand: none of them names an account');

        $this->signIn('bob');
        self::assertFalse($this->letsIn($annas));
        self::assertFalse($this->letsIn('x' . $annas));
        self::assertTrue($this->letsIn($annas, new class {}), 'a page of the site is nobody\'s desktop');

        AuthContextStore::setUser(null);
        self::assertFalse($this->letsIn($annas), 'nor when nobody is signed in');
    }

    private function signIn(string $who): void
    {
        AuthContextStore::setUser(new UserPrincipal(new PlatformUser(id: $who, email: $who . '@console.test', passwordHash: 'x', displayName: $who, role: UserRole::Member, tenantId: 'museum')));
    }

    private function letsIn(?string $drawnFor, ?object $payload = null): bool
    {
        $payload ??= new class implements OsMemberSurfaceInterface {};
        $context = (new \ReflectionClass(RequestPipelineContext::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty($context, 'requestDto'))->setValue($context, $payload);
        (new \ReflectionProperty($context, 'request'))->setValue($context, new Request('POST', '/os/intent', $drawnFor === null ? [] : ['x-os-account' => $drawnFor], [], [], [], []));
        try {
            (new OsDesktopOfAnother())->handle($context);

            return true;
        } catch (AuthenticationRequiredException) {
            return false;
        }
    }
}
