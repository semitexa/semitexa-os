<?php

declare(strict_types=1);

namespace Semitexa\Os\Tests\Unit\Auth;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Auth\AuthResult;
use Semitexa\Core\Pipeline\Exception\AccessDeniedException;
use Semitexa\Core\Pipeline\RequestPipelineContext;
use Semitexa\Core\Tenant\DefaultTenantContext;
use Semitexa\Core\Tenant\TenantContextStoreInterface;
use Semitexa\Os\Application\Payload\Request\PasswordChangePayload;
use Semitexa\Os\Application\Payload\Request\PreferencesPayload;
use Semitexa\Os\Application\Payload\Request\SnapshotPayload;
use Semitexa\Os\Application\Payload\Request\PromptsAppPayload;
use Semitexa\Os\Application\Payload\Request\QueuesAppPayload;
use Semitexa\Os\Application\Payload\Request\SettingsAppPayload;
use Semitexa\Os\Application\Payload\Request\TerminalAppPayload;
use Semitexa\Os\Application\Payload\Request\UpdatesAppPayload;
use Semitexa\Os\Application\Payload\Request\NotesAppPayload;
use Semitexa\Os\Application\Payload\Request\ProcessFeedPayload;
use Semitexa\Os\Application\Payload\Request\ProcessListPayload;
use Semitexa\Os\Application\Payload\Request\ProcessReportPayload;
use Semitexa\Os\Application\Service\OsAuthPolicy;
use Semitexa\Os\Domain\Contract\OsContentSurfaceInterface;
use Semitexa\Os\Domain\Contract\OsMemberSurfaceInterface;
use Semitexa\Os\Domain\Contract\OsOperatorSurfaceInterface;
use Semitexa\Os\Domain\Contract\OsSurfacePayloadInterface;
use Semitexa\Os\Pipeline\OsAdminGate;
use Semitexa\Platform\User\Auth\UserPrincipal;
use Semitexa\Platform\User\Domain\Enum\UserRole;
use Semitexa\Platform\User\Domain\Model\PlatformUser;
use Semitexa\Testing\Traits\BuildsContainerManagedObjects;

/**
 * A member is a signed-in person of a site who is not on its staff. The
 * console opens for them only what says it is for members.
 */
final class OsMemberRoleSurfaceTest extends TestCase
{
    use BuildsContainerManagedObjects;

    #[Test]
    public function a_member_opens_settings_and_changes_their_own_password(): void
    {
        $this->assertAdmitted(UserRole::Member, new SettingsAppPayload());
        $this->assertAdmitted(UserRole::Member, new PasswordChangePayload());
    }

    /** idea-os-member-shell-403-preferences-snapshot: the shell asks for both on boot, and a 403 broke it for every member. */
    #[Test]
    public function a_member_s_shell_reads_its_preferences_and_snapshot(): void
    {
        $this->assertAdmitted(UserRole::Member, new PreferencesPayload());
        $this->assertAdmitted(UserRole::Member, new SnapshotPayload());
    }

    #[Test]
    public function a_member_is_refused_a_surface_that_does_not_say_members(): void
    {
        $unmarked = new class () implements OsSurfacePayloadInterface {};
        $content = new class () implements OsContentSurfaceInterface {};
        // verify:accept-test-change ProcessListPayload is a member surface now (tk-os-editor-sees-own-processes); the unmarked and content cases still pin the refusal
        foreach ([$unmarked, $content, new NotesAppPayload()] as $surface) {
            $this->assertRefused(UserRole::Member, $surface, 'This is not open to members.');
        }
    }

    #[Test]
    public function a_member_never_opens_the_install_s_apps_or_the_prompts(): void
    {
        foreach ([new TerminalAppPayload(), new UpdatesAppPayload(), new QueuesAppPayload(), new PromptsAppPayload()] as $surface) {
            $this->assertRefused(UserRole::Member, $surface);
        }
        // Even a surface that claimed members too stays the owner's.
        $both = new class () implements OsOperatorSurfaceInterface, OsMemberSurfaceInterface {};
        $this->assertRefused(UserRole::Member, $both, 'Only an owner of this install opens this.');
        self::assertTrue(OsAdminGate::roleOpens(UserRole::Owner, $both));
    }

    #[Test]
    public function the_staff_roles_open_what_they_opened_before(): void
    {
        $member = new class () implements OsMemberSurfaceInterface {};
        // A member-only marker is not a content marker: an editor's rights are unchanged.
        self::assertFalse(OsAdminGate::roleOpens(UserRole::Editor, $member));
        self::assertTrue(OsAdminGate::roleOpens(UserRole::Admin, $member));
        foreach ([UserRole::Owner, UserRole::Admin, UserRole::Editor] as $role) {
            $this->assertAdmitted($role, new SettingsAppPayload());
            $this->assertAdmitted($role, new NotesAppPayload());
        }
        // verify:accept-test-change the processes panel now opens for every role (tk-os-editor-sees-own-processes, approved by the operator); every_role_opens_the_processes_panel pins it
    }

    /**
     * Every role sees the processes it started (the registry keeps each to its
     * own; tk-os-editor-sees-own-processes), so the panel, its feed and the
     * report endpoint open for all of them.
     */
    #[Test]
    public function every_role_opens_the_processes_panel(): void
    {
        foreach ([ProcessListPayload::class, ProcessFeedPayload::class, ProcessReportPayload::class] as $surface) {
            foreach ([UserRole::Owner, UserRole::Admin, UserRole::Editor, UserRole::Member] as $role) {
                self::assertTrue(OsAdminGate::roleOpens($role, $surface), $role->value . ' opens ' . $surface);
            }
        }
    }

    #[Test]
    public function a_member_of_one_site_opens_nothing_at_another(): void
    {
        // The root site is another site to a member of site-a.
        $here = self::createStub(TenantContextStoreInterface::class);
        $here->method('tryGet')->willReturn(new DefaultTenantContext());

        $this->assertRefused(UserRole::Member, new SettingsAppPayload(), 'This account belongs to another site.', $here);
    }

    // verify:accept-test-change a_member_is_offered_and_runs_no_skills is replaced by OsMemberAudienceTest: a member now has their site's scope and is offered what says it is for members (tk-osbase-app-audience)

    /**
     * CodeRabbit, os#41: the sign-in sends an account whose password an
     * operator issued to /os/app/settings; a member must get there and
     * through the password change, and nowhere else.
     */
    #[Test]
    public function a_member_with_an_issued_password_reaches_settings_and_changes_it(): void
    {
        foreach ([new SettingsAppPayload(), new PasswordChangePayload()] as $surface) {
            $this->gate()->handle($this->contextFor(UserRole::Member, $surface, issuedPassword: true));
        }
        try {
            $this->gate()->handle($this->contextFor(UserRole::Member, new NotesAppPayload(), issuedPassword: true));
            self::fail('A member owing a password opened Notes.');
        } catch (AccessDeniedException $e) {
            self::assertStringContainsString('Replace the password your operator issued', $e->getMessage());
        }
    }

    private function assertAdmitted(UserRole $role, object $payload): void
    {
        $this->gate()->handle($this->contextFor($role, $payload));
        $this->addToAssertionCount(1);
    }

    private function assertRefused(UserRole $role, object $payload, ?string $message = null, ?TenantContextStoreInterface $tenants = null): void
    {
        try {
            $this->gate($tenants)->handle($this->contextFor($role, $payload));
            self::fail(sprintf('A %s opened %s.', $role->value, $payload::class));
        } catch (AccessDeniedException $e) {
            if ($message !== null) {
                self::assertSame($message, $e->getMessage());
            }
        }
    }

    private function gate(?TenantContextStoreInterface $tenants = null): OsAdminGate
    {
        $policy = $this->createWithDependencies(OsAuthPolicy::class, ['authFlag' => '1']);
        self::assertTrue($policy->isRequired(), 'the gate is inert unless auth is required');

        return $this->createWithDependencies(OsAdminGate::class, $tenants === null ? ['policy' => $policy] : ['policy' => $policy, 'tenants' => $tenants]);
    }

    private function contextFor(UserRole $role, object $payload, bool $issuedPassword = false): RequestPipelineContext
    {
        $user = new PlatformUser(id: 'u1', email: 'm@example.test', passwordHash: 'x', tenantId: $role === UserRole::Owner ? '' : 'site-a', role: $role, passwordIssuedByOperator: $issuedPassword);
        $context = (new \ReflectionClass(RequestPipelineContext::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(RequestPipelineContext::class, 'requestDto'))->setValue($context, $payload);
        (new \ReflectionProperty(RequestPipelineContext::class, 'authResult'))->setValue($context, new AuthResult(true, new UserPrincipal($user)));

        return $context;
    }
}
