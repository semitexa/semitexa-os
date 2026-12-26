<?php

declare(strict_types=1);

namespace Semitexa\Os\Tests\Unit\Asset;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Os\Application\Handler\PayloadHandler\OsShellHandler;
use Semitexa\Os\Application\Service\OsAdminSession;
use Semitexa\Platform\User\Domain\Enum\UserRole;
use Semitexa\Platform\User\Domain\Model\PlatformUser;
use Semitexa\Testing\Traits\BuildsContainerManagedObjects;

/**
 * A product on the shell must not look like a demo of the shell
 * (tk-osbase-product-branding, scenario 3): a member's boot payload offers no
 * leisure (Chill), no graph (Ambient's Workspace) and no X-Ray, and the shell
 * keeps each of them shut when the payload says so, a click included.
 */
final class MemberShellModesTest extends TestCase
{
    use BuildsContainerManagedObjects;

    #[Test]
    public function a_member_s_boot_payload_offers_no_assistant_mode_and_no_x_ray(): void
    {
        $member = $this->features(UserRole::Member);
        self::assertSame(['webApps', 'operator', 'assistant'], array_keys($member));
        self::assertFalse($member['assistant'], 'no Ambient (and its graph) and no Chill');
        self::assertFalse($member['operator'], 'no X-Ray');

        self::assertTrue($this->features(UserRole::Owner)['operator'], 'the owner still has X-Ray');
        self::assertFalse($this->features(UserRole::Editor)['operator']);
    }

    #[Test]
    public function the_shell_keeps_each_mode_shut_when_the_payload_does(): void
    {
        $shell = file_get_contents(__DIR__ . '/../../../src/Application/Static/js/shell.js');
        self::assertIsString($shell);

        // Without the assistant the mode switch has no buttons, and the OS opens in Focus; with it, in the chat, the first of three.
        self::assertStringContainsString("const ASSISTANT = HAS.assistant !== false;", $shell);
        self::assertStringContainsString("const HOME = ASSISTANT ? 'ambient' : 'focus';", $shell);
        self::assertStringContainsString("const modes = ASSISTANT ? ['ambient','focus','chill'] : [];", $shell);
        self::assertStringContainsString("if (act === 'mode') { if (!ASSISTANT) return;", $shell, 'a forged mode click');
        // X-Ray: no button, no rail, and a forged click does nothing.
        self::assertStringContainsString("const IS_OPERATOR = HAS.operator === true;", $shell);
        self::assertStringContainsString("(IS_OPERATOR ? '<button class=\"os-xray-toggle'", $shell);
        self::assertStringContainsString("if (!IS_OPERATOR) return '';", $shell);
        self::assertStringContainsString("else if (act === 'xray') { if (!IS_OPERATOR) return;", $shell);
    }

    /** @return array<string, bool> */
    private function features(UserRole $role): array
    {
        $handler = $this->createWithDependencies(OsShellHandler::class, [
            'admins' => $this->createWithDependencies(OsAdminSession::class),
        ]);
        $user = new PlatformUser(id: 'u-' . $role->value, email: $role->value . '@museum.test', passwordHash: 'x', role: $role, tenantId: 'museum');

        /** @var array<string, bool> */
        return (new \ReflectionMethod(OsShellHandler::class, 'features'))->invoke($handler, $user);
    }
}
