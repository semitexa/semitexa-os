<?php

declare(strict_types=1);

namespace Semitexa\Os\Tests\Unit\Auth;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Auth\Context\AuthContextStore;
use Semitexa\Core\Auth\AuthResult;
use Semitexa\Core\Pipeline\Exception\AccessDeniedException;
use Semitexa\Core\Pipeline\RequestPipelineContext;
use Semitexa\Core\Tenant\DefaultTenantContext;
use Semitexa\Core\Tenant\TenantContextStoreInterface;
use Semitexa\Os\Application\Payload\Request\PasswordChangePayload;
use Semitexa\Os\Application\Payload\Request\PromptsAppPayload;
use Semitexa\Os\Application\Payload\Request\QueuesAppPayload;
use Semitexa\Os\Application\Payload\Request\SettingsAppPayload;
use Semitexa\Os\Application\Payload\Request\TerminalAppPayload;
use Semitexa\Os\Application\Payload\Request\UpdatesAppPayload;
use Semitexa\Os\Application\Payload\Request\NotesAppPayload;
use Semitexa\Os\Application\Payload\Request\ProcessListPayload;
use Semitexa\Os\Application\Service\OsAuthPolicy;
use Semitexa\Os\Application\Service\OsSkillScope;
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

    #[Test]
    public function a_member_is_refused_a_surface_that_does_not_say_members(): void
    {
        $unmarked = new class () implements OsSurfacePayloadInterface {};
        $content = new class () implements OsContentSurfaceInterface {};
        foreach ([$unmarked, $content, new NotesAppPayload(), new ProcessListPayload()] as $surface) {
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
        self::assertFalse(OsAdminGate::roleOpens(UserRole::Editor, ProcessListPayload::class));
        self::assertTrue(OsAdminGate::roleOpens(UserRole::Admin, ProcessListPayload::class));
    }

    #[Test]
    public function a_member_of_one_site_opens_nothing_at_another(): void
    {
        // The root site is another site to a member of site-a.
        $here = self::createStub(TenantContextStoreInterface::class);
        $here->method('tryGet')->willReturn(new DefaultTenantContext());

        $this->assertRefused(UserRole::Member, new SettingsAppPayload(), 'This account belongs to another site.', $here);
    }

    /** Fable, member-account-kind: the site's skills are its staff's tools; the shell listed them to a member. */
    #[Test]
    public function a_member_is_offered_and_runs_no_skills(): void
    {
        $userBefore = AuthContextStore::getUser();
        $resultBefore = AuthContextStore::getResult();
        try {
            $scope = $this->createWithDependencies(OsSkillScope::class, ['policy' => $this->createWithDependencies(OsAuthPolicy::class, ['authFlag' => '1'])]);
            AuthContextStore::setUser(new UserPrincipal(new PlatformUser(id: 'u1', email: 'm@example.test', passwordHash: 'x', tenantId: 'site-a', role: UserRole::Member)));
            self::assertNull($scope->forCurrentRequest());
            AuthContextStore::setUser(new UserPrincipal(new PlatformUser(id: 'u2', email: 'e@example.test', passwordHash: 'x', tenantId: 'site-a', role: UserRole::Editor)));
            self::assertNotNull($scope->forCurrentRequest(), 'an editor keeps the site\'s skills');
        } finally {
            AuthContextStore::clear();
            if ($userBefore !== null) {
                AuthContextStore::setUser($userBefore);
            }
            if ($resultBefore !== null) {
                AuthContextStore::setResult($resultBefore);
            }
        }
    }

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
