<?php

declare(strict_types=1);

namespace Semitexa\Os\Tests\Unit\Auth;

require_once __DIR__ . '/../../Fixtures/HasAnOsChat.php';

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
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Core\Session\SessionInterface;
use Semitexa\Os\Application\Handler\PayloadHandler\OpenDialogHandler;
use Semitexa\Os\Application\Payload\Session\OsAdminSessionSegment;
use Semitexa\Os\Application\Service\OsAdminSession;
use Semitexa\Platform\User\Domain\Contract\PlatformUserRepositoryInterface;
use Semitexa\Core\Pipeline\Exception\AccessDeniedException;
use Semitexa\Core\Pipeline\RequestPipelineContext;
use Semitexa\Core\Tool\AppCatalog;
use Semitexa\Core\Tool\AppWindow;
use Semitexa\Core\Tool\AsApp;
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
use Semitexa\Os\Tests\Fixtures\HasAnOsChat;
use Semitexa\Platform\Settings\Domain\Contract\SettingsStoreInterface;
use Semitexa\Platform\User\Application\Service\CurrentAppAccess;
use Semitexa\Platform\User\Auth\UserPrincipal;
use Semitexa\Platform\User\Domain\Enum\UserRole;
use Semitexa\Platform\User\Domain\Model\PlatformUser;

/**
 * A member is offered what says it is for members ({@see ToolAudience}), and
 * nothing a site's staff are offered changes (tk-osbase-app-audience).
 */
final class OsMemberAudienceTest extends TestCase
{
    use HasAnOsChat;

    private ?\Semitexa\Core\Auth\AuthenticatableInterface $userBefore = null;

    private ?AuthResult $resultBefore = null;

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

    /**
     * Fable, app-audience: the shell is a public route, so a request whose
     * user was not read (an auth handler that threw) still had the member's
     * scope from the session, and every staff skill was listed to it.
     */
    #[Test]
    public function a_request_whose_user_was_not_read_is_offered_what_a_member_is(): void
    {
        $manifest = $this->siteManifest();
        AuthContextStore::clear();
        self::assertSame(['Settings', 'audience-member-tool'], self::sorted(self::names($this->access()->narrow($manifest))));
        self::assertFalse($this->access()->isStaff());
    }

    /**
     * Fable, app-audience: a member was told 403 for a staff app and 422 for
     * one that does not exist, which named the staff's apps; and a ref gave
     * their Settings window the title of a staff page of the graph.
     */
    #[Test]
    public function the_dialog_opener_tells_a_member_nothing_of_the_staff_s_apps_or_pages(): void
    {
        $member = new PlatformUser(id: 'm1', email: 'm1@example.test', passwordHash: 'x', tenantId: 'museum', role: UserRole::Member);
        AuthContextStore::setUser(new UserPrincipal($member));
        $handler = $this->dialogOpener($member);

        $answers = [];
        foreach (['Notes', 'No Such App'] as $skill) {
            $payload = new OpenDialogPayload();
            $payload->setSkill($skill);
            $response = $handler->handle($payload, new ResourceResponse());
            $answers[] = [$response->getStatusCode(), str_replace($skill, '?', (string) $response->getContent())];
        }
        self::assertSame(422, $answers[0][0]);
        self::assertSame($answers[1], $answers[0], 'a staff app is answered as one that does not exist');

        $payload = new OpenDialogPayload();
        $payload->setSkill('Settings');
        $payload->setRef('regmus:page:12');
        $opened = json_decode((string) $handler->handle($payload, new ResourceResponse())->getContent(), true);
        self::assertIsArray($opened);
        $dialog = $opened['dialog'] ?? null;
        self::assertIsArray($dialog);
        self::assertSame('Settings', $dialog['title'] ?? null);
        self::assertSame('/os/app/settings', $dialog['entry'] ?? null, 'the entry carries no ref');

        // Review, os#72: a link they followed opened the app's first page and said it was the record.
        $payload = new OpenDialogPayload();
        $payload->setHref('/os/app/settings?ref=42');
        $opened = json_decode((string) $handler->handle($payload, new ResourceResponse())->getContent(), true);
        self::assertIsArray($opened);
        self::assertIsArray($opened['dialog'] ?? null);
        self::assertSame(['Settings', '/os/app/settings?ref=42'], [$opened['dialog']['title'] ?? null, $opened['dialog']['entry'] ?? null]);
    }

    /**
     * A link inside a window to a record of an app opens that app at the record
     * as a child window (tk-os-window-opens-record); a link no app claims, or
     * one that names no record, opens nothing.
     */
    #[Test]
    public function a_link_to_a_record_opens_its_app_as_a_child_window(): void
    {
        $admin = new PlatformUser(id: 'a1', email: 'a1@example.test', passwordHash: 'x', tenantId: 'museum', role: UserRole::Admin);
        AuthContextStore::setUser(new UserPrincipal($admin));
        $handler = $this->dialogOpener($admin);
        (new \ReflectionProperty($handler, 'graph'))->setValue($handler, $this->createMock(\Semitexa\Weave\Domain\Contract\GraphStoreInterface::class));

        $store = (new \ReflectionProperty($handler, 'dialogs'))->getValue($handler);
        self::assertInstanceOf(OpenDialogStore::class, $store);
        $parent = $store->open('Settings', 'Settings', null, '/os/app/settings')['id'];
        $payload = new OpenDialogPayload();
        $payload->setHref('/os/app/settings?ref=42&tab=x');
        $payload->setParentId($parent);
        self::assertSame([], $payload->validate());
        $opened = json_decode((string) $handler->handle($payload, new ResourceResponse())->getContent(), true);
        self::assertIsArray($opened);
        $dialog = $opened['dialog'] ?? null;
        self::assertIsArray($dialog);
        self::assertSame('Settings', $dialog['skill'] ?? null);
        self::assertSame('/os/app/settings?ref=42', $dialog['entry'] ?? null);
        self::assertSame($parent, $dialog['parentId'] ?? null);

        // Review, os#72: closing a window left the windows opened from its windows.
        $child = (string) ($dialog['id'] ?? '');
        $store->open('Settings', 'Settings', null, '/os/app/settings?ref=43', $child);
        $other = $store->open('Settings', 'Settings', null, '/os/app/settings')['id'];
        $store->close($parent);
        self::assertSame([$other], array_column($store->list(), 'id'));
        $store->close($other);
        // verify:accept-test-change a link opens no window at the limit now, so there is no parent to spare and no tree to re-hang: the oldest window goes, and a parent is older than what it opened
        // Review, os#72: at the limit a followed link closed another window, with what was typed in it.
        $parent = $store->open('Settings', 'Settings', null, '/os/app/settings')['id'];
        $payload->setParentId($parent);
        for ($i = 1; $i < OpenDialogStore::MAX_DIALOGS; $i++) {
            $store->open('Settings', 'Settings', null, '/os/app/settings');
        }
        $full = $store->list();
        self::assertCount(24, $full);
        $answer = $handler->handle($payload, new ResourceResponse());
        self::assertSame([409, '{"error":"Too many windows are open."}'], [$answer->getStatusCode(), $answer->getContent()]);
        self::assertSame($full, $store->list());
        array_map($store->close(...), array_slice(array_column($full, 'id'), 1));

        // Review, os#72: the window was closed while its link was on the way, and the record's window outlived it.
        $store->close($parent);
        self::assertSame(409, $handler->handle($payload, new ResourceResponse())->getStatusCode());
        self::assertSame([], $store->list());

        foreach (['/os/app/nowhere?ref=42', '/os/app/settings'] as $href) {
            $payload = new OpenDialogPayload();
            $payload->setHref($href);
            self::assertSame(422, $handler->handle($payload, new ResourceResponse())->getStatusCode(), $href);
        }

        $payload = new OpenDialogPayload();
        $payload->setHref('https://elsewhere.test/os/app/settings?ref=1');
        self::assertArrayHasKey('href', $payload->validate());
    }

    /**
     * A link may name a window its app declares (#[AppWindow]), with a record or without one, and the
     * window's page is told which it is. `window` of any other page means what it meant there.
     */
    #[Test]
    public function a_link_to_a_window_an_app_declares_opens_that_window(): void
    {
        $catalog = (new \ReflectionProperty(CurrentAppAccess::class, 'catalog'))->getValue();
        CurrentAppAccess::useCatalog(new AppCatalog(classes: [OsAudienceFixtureSettingsWithWindows::class]));
        try {
            $this->signIn(UserRole::Admin, 'a1');
            $handler = $this->dialogOpener(new PlatformUser(id: 'a1', email: 'a1@example.test', passwordHash: 'x', tenantId: 'museum', role: UserRole::Admin));
            (new \ReflectionProperty($handler, 'graph'))->setValue($handler, $this->createMock(\Semitexa\Weave\Domain\Contract\GraphStoreInterface::class));

            $opened = [];
            foreach (['?ref=42&window=quick', '?window=quick', '?ref=42&window=30d', '?window=30d', '?window[]=quick', '?window='] as $asked) {
                $payload = new OpenDialogPayload();
                $payload->setHref('/os/app/settings' . $asked);
                $answer = $handler->handle($payload, new ResourceResponse());
                $said = json_decode((string) $answer->getContent(), true);
                self::assertIsArray($said);
                $opened[$asked] = is_array($said['dialog'] ?? null) ? $said['dialog']['entry'] : $answer->getStatusCode();
            }
        } finally {
            CurrentAppAccess::useCatalog($catalog instanceof AppCatalog ? $catalog : null);
        }

        self::assertSame([
            '?ref=42&window=quick' => '/os/app/settings?ref=42&window=quick',
            '?window=quick' => '/os/app/settings?window=quick',
            '?ref=42&window=30d' => '/os/app/settings?ref=42',
            '?window=30d' => 422,
            '?window[]=quick' => 422,
            '?window=' => 422,
        ], $opened);
    }

    private function dialogOpener(PlatformUser $user): OpenDialogHandler
    {
        $users = new class ($user) implements PlatformUserRepositoryInterface {
            public function __construct(private PlatformUser $user) {}
            public function update(PlatformUser $user): void {}
            public function save(PlatformUser $user): void {}
            public function findById(string $id): ?PlatformUser { return $this->user->getId() === $id ? $this->user : null; }
            public function findByEmail(string $email, ?string $tenantId = null): ?PlatformUser { return $this->user->getEmail() === $email ? $this->user : null; }
            public function findAll(?string $tenantId = null, bool $includeDisabled = false): array { return [$this->user]; }
            public function delete(string $id): void {}
        };
        $segment = new OsAdminSessionSegment();
        $segment->signIn($user->getId());
        $session = new class ($segment) implements SessionInterface {
            public function __construct(private OsAdminSessionSegment $segment) {}
            /**
             * @template T of object
             * @param class-string<T> $payloadClass
             * @return T
             */
            public function getPayload(string $payloadClass): object
            {
                $payload = $payloadClass === OsAdminSessionSegment::class ? $this->segment : new $payloadClass();
                \assert($payload instanceof $payloadClass);

                return $payload;
            }
            public function setPayload(object $payload): void {}
            public function regenerate(): void {}
            public function get(string $key, mixed $default = null): mixed { return $default; }
            public function set(string $key, mixed $value): void {}
            public function has(string $key): bool { return false; }
            public function remove(string $key): void {}
            public function clear(): void {}
            public function getId(): string { return 'sess'; }
            public function flash(string $key, mixed $value): void {}
            public function getFlash(string $key, mixed $default = null): mixed { return $default; }
            public function save(): void {}
        };

        $handler = new OpenDialogHandler();
        foreach ([
            'session' => $session,
            'skillScope' => $this->createWithDependencies(OsSkillScope::class, [
                'policy' => $this->policy(),
                'admins' => $this->createWithDependencies(OsAdminSession::class, ['users' => $users]),
            ]),
            'skills' => new TenantSkillScope(),
            'access' => $this->access(),
            'dialogs' => $this->createWithDependencies(OpenDialogStore::class, ['settings' => self::settings()]),
        ] as $property => $value) {
            (new \ReflectionProperty($handler, $property))->setValue($handler, $value);
        }

        return $handler;
    }

    /** POST /os/skill names a skill itself; the runner asks the narrowed manifest, so a staff skill does not run. */
    #[Test]
    public function a_member_s_direct_approve_of_a_staff_skill_is_refused(): void
    {
        $runner = $this->createWithDependencies(SkillLoopRunner::class, [
            ...$this->osChat(),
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

    /**
     * Everyone keeps their own open windows (tk-os-console-private-per-user):
     * a member sees none of the staff's, and one of the staff none of another's.
     */
    #[Test]
    public function a_member_s_open_windows_are_their_own(): void
    {
        $store = $this->createWithDependencies(OpenDialogStore::class, ['settings' => self::settings()]);

        $this->signIn(UserRole::Admin);
        $store->open('Notes', 'Notes', null, '/os/app/notes');
        self::assertSame(['Notes'], self::skills($store->list()));
        $this->signIn(UserRole::Editor, 'u2');
        self::assertSame([], self::skills($store->list()), 'another of the staff sees none of them');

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

#[AsTool(name: 'audience-member-tool', audience: ToolAudience::Members)]
final class OsAudienceFixtureMemberTool
{
}

/** Settings as it is, with one window more. */
#[AsApp(name: 'Settings', title: 'Settings', entry: '/os/app/settings')]
#[AppWindow('quick', buttons: ['save'])]
final class OsAudienceFixtureSettingsWithWindows
{
}
