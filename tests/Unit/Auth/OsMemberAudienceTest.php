<?php

declare(strict_types=1);

namespace Semitexa\Os\Tests\Unit\Auth;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Assistant\Application\Service\TenantSkillScope;
use Semitexa\Assistant\Domain\Enum\AiArgumentPolicy;
use Semitexa\Assistant\Domain\Enum\AiConfirmationMode;
use Semitexa\Assistant\Domain\Enum\AiExecutionKind;
use Semitexa\Assistant\Domain\Enum\AiRiskLevel;
use Semitexa\Assistant\Domain\Model\ScopedSkillManifest;
use Semitexa\Assistant\Domain\Model\SkillEntry;
use Semitexa\Assistant\Domain\Model\SkillManifest;
use Semitexa\Assistant\Domain\Model\SkillScope;
use Semitexa\Auth\Context\AuthContextStore;
use Semitexa\Core\Auth\AuthResult;
use Semitexa\Core\Pipeline\Exception\AccessDeniedException;
use Semitexa\Core\Pipeline\RequestPipelineContext;
use Semitexa\Core\Tool\AsTool;
use Semitexa\Core\Tool\ToolAudience;
use Semitexa\Os\Application\Payload\Request\ApproveSkillPayload;
use Semitexa\Os\Application\Payload\Request\DialogClosePayload;
use Semitexa\Os\Application\Payload\Request\DialogStatePayload;
use Semitexa\Os\Application\Payload\Request\DialogsListPayload;
use Semitexa\Os\Application\Payload\Request\IntentPayload;
use Semitexa\Os\Application\Payload\Request\OpenDialogPayload;
use Semitexa\Os\Application\Service\OpenDialogStore;
use Semitexa\Os\Application\Service\OsAuthPolicy;
use Semitexa\Os\Application\Service\OsConsoleAccess;
use Semitexa\Os\Application\Service\OsSkillScope;
use Semitexa\Os\Application\Service\SkillLoopRunner;
use Semitexa\Os\Domain\Enum\IntentDecision;
use Semitexa\Os\Pipeline\OsAdminGate;
use Semitexa\Platform\Settings\Domain\Contract\SettingsStoreInterface;
use Semitexa\Platform\User\Auth\UserPrincipal;
use Semitexa\Platform\User\Domain\Enum\UserRole;
use Semitexa\Platform\User\Domain\Model\PlatformUser;
use Semitexa\Testing\Traits\BuildsContainerManagedObjects;

/**
 * A member is offered what says it is for members ({@see ToolAudience}), and
 * nothing a site's staff are offered changes (tk-osbase-app-audience).
 */
final class OsMemberAudienceTest extends TestCase
{
    use BuildsContainerManagedObjects;

    private mixed $userBefore = null;

    private mixed $resultBefore = null;

    protected function setUp(): void
    {
        $this->userBefore = AuthContextStore::getUser();
        $this->resultBefore = AuthContextStore::getResult();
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

    #[Test]
    public function a_member_is_offered_only_what_says_it_is_for_members(): void
    {
        $manifest = $this->siteManifest();
        $offered = self::names($manifest);
        foreach (['Settings', 'Notes', 'audience-member-tool', 'a-command'] as $skill) {
            self::assertContains($skill, $offered, $skill . ' is not in the manifest, so its absence below proves nothing');
        }

        $this->signIn(UserRole::Member);
        self::assertSame(['Settings', 'audience-member-tool'], self::sorted(self::names($this->access()->narrow($manifest))));
    }

    /** What the site's staff are offered is what they were offered: the rule asks only about members. */
    #[Test]
    public function the_staff_are_offered_what_they_were(): void
    {
        $manifest = $this->siteManifest();
        $this->signIn(UserRole::Admin);
        self::assertSame($offered = self::names($manifest), self::names($this->access()->narrow($manifest)));

        foreach ([UserRole::Owner, UserRole::Editor] as $role) {
            $this->signIn($role);
            $left = self::names($this->access()->narrow($manifest));
            foreach (['Notes', 'a-command', 'audience-member-tool', 'Settings'] as $skill) {
                self::assertContains($skill, $left, "{$role->value} lost {$skill}");
            }
        }
        self::assertNotSame([], $offered);
    }

    /** The dialog opener asks the same rule: a member's Notes is refused, their Settings opens. */
    #[Test]
    public function the_dialog_opener_offers_a_member_what_the_launcher_does(): void
    {
        $manifest = $this->siteManifest();
        $this->signIn(UserRole::Member);
        self::assertTrue($this->access()->offers(self::entry($manifest, 'Settings')));
        self::assertFalse($this->access()->offers(self::entry($manifest, 'Notes')));

        $this->signIn(UserRole::Editor);
        self::assertTrue($this->access()->offers(self::entry($manifest, 'Notes')), 'an editor keeps Notes');
    }

    /** POST /os/skill names a skill itself; the runner asks the narrowed manifest, so a staff skill does not run. */
    #[Test]
    public function a_member_s_direct_approve_of_a_staff_skill_is_refused(): void
    {
        $runner = $this->createWithDependencies(SkillLoopRunner::class, [
            'scopes' => new TenantSkillScope(),
            'access' => $this->access(),
        ]);
        $this->signIn(UserRole::Member);

        $approved = $runner->approveAndExecute('open notes', 'Notes', [], SkillScope::forTenant('museum'));
        self::assertSame(IntentDecision::Error, $approved->decision);
        self::assertSame("Unknown skill 'Notes' — rejected.", $approved->error);
    }

    /** Before the runner, the gate: the chat's routes stay the staff's, the windows' routes open to members. */
    #[Test]
    public function a_member_reaches_the_window_routes_and_not_the_chat(): void
    {
        foreach ([new OpenDialogPayload(), new DialogsListPayload(), new DialogStatePayload(), new DialogClosePayload()] as $payload) {
            $this->gate()->handle($this->contextFor(UserRole::Member, $payload));
        }
        foreach ([new ApproveSkillPayload(), new IntentPayload()] as $payload) {
            try {
                $this->gate()->handle($this->contextFor(UserRole::Member, $payload));
                self::fail('A member reached ' . $payload::class);
            } catch (AccessDeniedException $e) {
                self::assertSame('This is not open to members.', $e->getMessage());
            }
        }
    }

    #[Test]
    public function a_member_is_scoped_to_their_site_and_one_without_a_site_to_nothing(): void
    {
        $scope = $this->createWithDependencies(OsSkillScope::class, ['policy' => $this->policy()]);
        $this->signIn(UserRole::Member);
        $mine = $scope->forCurrentRequest();
        self::assertNotNull($mine);
        self::assertSame('museum', $mine->tenantId);
        self::assertFalse($mine->unrestricted);

        AuthContextStore::setUser(new UserPrincipal(new PlatformUser(id: 'u9', email: 'n@example.test', passwordHash: 'x', role: UserRole::Member)));
        self::assertNull($scope->forCurrentRequest());
    }

    /** The staff share one set of open windows; a member keeps their own, and sees none of the staff's. */
    #[Test]
    public function a_member_s_open_windows_are_their_own(): void
    {
        $store = $this->createWithDependencies(OpenDialogStore::class, ['settings' => self::settings()]);

        $this->signIn(UserRole::Admin);
        $store->open('Notes', 'Notes', null, '/os/app/notes');
        $this->signIn(UserRole::Editor, 'u2');
        self::assertSame(['Notes'], self::skills($store->list()), 'the staff share their windows, as before');

        $this->signIn(UserRole::Member, 'm1');
        self::assertSame([], self::skills($store->list()));
        $mine = $store->open('Settings', 'Settings', null, '/os/app/settings');

        $this->signIn(UserRole::Member, 'm2');
        self::assertSame([], self::skills($store->list()), 'another member sees none of them');
        self::assertNull($store->setState($mine['id'], 'minimized'), 'nor changes one');
        $store->close($mine['id']);

        $this->signIn(UserRole::Member, 'm1');
        self::assertSame(['Settings'], self::skills($store->list()));
        $this->signIn(UserRole::Admin);
        self::assertSame(['Notes'], self::skills($store->list()));
    }

    private function access(): OsConsoleAccess
    {
        return $this->createWithDependencies(OsConsoleAccess::class, ['policy' => $this->policy()]);
    }

    private function policy(): OsAuthPolicy
    {
        return $this->createWithDependencies(OsAuthPolicy::class, ['authFlag' => '1']);
    }

    private function gate(): OsAdminGate
    {
        return $this->createWithDependencies(OsAdminGate::class, ['policy' => $this->policy()]);
    }

    private function contextFor(UserRole $role, object $payload): RequestPipelineContext
    {
        $user = new PlatformUser(id: 'm1', email: 'm@example.test', passwordHash: 'x', tenantId: 'museum', role: $role);
        $context = (new \ReflectionClass(RequestPipelineContext::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(RequestPipelineContext::class, 'requestDto'))->setValue($context, $payload);
        (new \ReflectionProperty(RequestPipelineContext::class, 'authResult'))->setValue($context, new AuthResult(true, new UserPrincipal($user)));

        return $context;
    }

    private function signIn(UserRole $role, string $id = 'u1'): void
    {
        AuthContextStore::setUser(new UserPrincipal(new PlatformUser(
            id: $id,
            email: $id . '@example.test',
            passwordHash: 'x',
            tenantId: $role === UserRole::Owner ? '' : 'museum',
            role: $role,
        )));
    }

    /** The real manifest of the packages installed, plus a member tool and a command, which says nothing. */
    private function siteManifest(): ScopedSkillManifest
    {
        $skills = (new TenantSkillScope())->manifestFor(SkillScope::forTenant('museum'), SkillLoopRunner::OS_CHANNELS)->skills();
        $skills[] = self::skill('audience-member-tool', OsAudienceFixtureMemberTool::class);
        $skills[] = self::skill('a-command', null);

        return (new SkillManifest('semitexa.ai-skills/v1', 'now', $skills))->forChannels(SkillLoopRunner::OS_CHANNELS);
    }

    private static function skill(string $name, ?string $class): SkillEntry
    {
        return new SkillEntry(
            name: $name,
            sourceCommand: $class === null ? 'app:' . $name : null,
            summary: $name,
            useWhen: '',
            avoidWhen: '',
            riskLevel: AiRiskLevel::Low,
            confirmation: AiConfirmationMode::Never,
            supportsDryRun: false,
            argumentPolicy: AiArgumentPolicy::None,
            inputs: [],
            channels: ['web'],
            executionKind: AiExecutionKind::DirectCommand,
            skillClass: $class,
        );
    }

    private static function entry(ScopedSkillManifest $manifest, string $name): SkillEntry
    {
        foreach ($manifest->skills() as $skill) {
            if ($skill->name === $name) {
                return $skill;
            }
        }
        self::fail("No skill {$name}");
    }

    /** @return list<string> */
    private static function names(ScopedSkillManifest $manifest): array
    {
        return array_map(static fn (SkillEntry $s): string => $s->name, $manifest->skills());
    }

    /**
     * @param list<string> $names
     * @return list<string>
     */
    private static function sorted(array $names): array
    {
        sort($names);

        return $names;
    }

    /**
     * @param list<array<string, mixed>> $dialogs
     * @return list<mixed>
     */
    private static function skills(array $dialogs): array
    {
        return array_column($dialogs, 'skill');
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

            public function getAll(string $moduleKey): array
            {
                return [];
            }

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

#[AsTool(name: 'audience-member-tool', audience: ToolAudience::Members)]
final class OsAudienceFixtureMemberTool
{
}
