<?php

declare(strict_types=1);

namespace Semitexa\Os\Tests\Unit\Auth;

require_once __DIR__ . '/../../Fixtures/HasAnOsChat.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Assistant\Application\Service\TenantSkillScope;
use Semitexa\Assistant\Domain\Model\ScopedSkillManifest;
use Semitexa\Assistant\Domain\Model\SkillEntry;
use Semitexa\Assistant\Domain\Model\SkillScope;
use Semitexa\Auth\Context\AuthContextStore;
use Semitexa\Core\Auth\AuthenticatableInterface;
use Semitexa\Core\Auth\AuthResult;
use Semitexa\Core\Discovery\DiscoveredRoute;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Core\Pipeline\RequestPipelineContext;
use Semitexa\Core\Tenant\Layer\TenantLayerInterface;
use Semitexa\Core\Tenant\Layer\TenantLayerValueInterface;
use Semitexa\Core\Tenant\TenantContextInterface;
use Semitexa\Core\Tenant\TenantContextStoreInterface;
use Semitexa\Core\Tool\AppAccessInterface;
use Semitexa\Core\Tool\AppSiteState;
use Semitexa\Os\Application\Handler\PayloadHandler\DialogsListHandler;
use Semitexa\Os\Application\Payload\Request\DialogsListPayload;
use Semitexa\Os\Application\Payload\Request\NotesAppPayload;
use Semitexa\Os\Application\Payload\Request\NotesSavePayload;
use Semitexa\Os\Application\Payload\Request\TerminalAppPayload;
use Semitexa\Os\Application\Service\OpenDialogStore;
use Semitexa\Os\Application\Service\OsAuthPolicy;
use Semitexa\Os\Application\Service\OsConsoleAccess;
use Semitexa\Os\Application\Service\SkillLoopRunner;
use Semitexa\Os\Auth\OsDesktopPrincipal;
use Semitexa\Os\Domain\Enum\IntentDecision;
use Semitexa\Core\Discovery\AttributeDiscovery;
use Semitexa\Os\Domain\Enum\WindowMode;
use Semitexa\Platform\Settings\Domain\Contract\SettingsStoreInterface;
use Semitexa\Os\Application\Ui\Form\UserExtensionAction;
use Semitexa\Os\Application\Ui\Form\UserResetLinkAction;
use Semitexa\Os\Application\Ui\Form\UserSaveAction;
use Semitexa\Os\Tests\Fixtures\HasAnOsChat;
use Semitexa\Platform\User\Application\Service\CurrentAppAccess;
use Semitexa\Platform\User\Application\Service\RequestSite;
use Semitexa\Platform\User\Auth\UserPrincipal;
use Semitexa\Platform\User\Domain\Contract\PlatformUserRepositoryInterface;
use Semitexa\Platform\User\Domain\Enum\UserRole;
use Semitexa\Platform\User\Domain\Exception\AppClosedException;
use Semitexa\Platform\User\Domain\Model\PlatformUser;
use Semitexa\Platform\User\Pipeline\AppAccessGate;
use Semitexa\PlatformUi\Application\Service\Submit\UiFormSubmitActionInterface;
use Semitexa\PlatformUi\Domain\Model\Event\UiFormSubmitActionContext;
use Semitexa\PlatformUi\Domain\Model\Event\UiFormSubmitResult;

/**
 * tk-os-app-access: what a site says about an app is answered alike by the launcher's list, the
 * dialog opener's rule, the approve route, the list of open windows and the route gate.
 */
final class OsAppAccessTest extends TestCase
{
    use HasAnOsChat;

    private ?AuthenticatableInterface $userBefore = null;
    private ?AuthResult $resultBefore = null;
    private mixed $catalogBefore = null;

    protected function setUp(): void
    {
        $this->userBefore = AuthContextStore::getUser();
        $this->resultBefore = AuthContextStore::getResult();
        $this->catalogBefore = (new \ReflectionProperty(CurrentAppAccess::class, 'catalog'))->getValue();
        CurrentAppAccess::useCatalog(null);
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
        CurrentAppAccess::useCatalog($this->catalogBefore instanceof \Semitexa\Core\Tool\AppCatalog ? $this->catalogBefore : null);
    }

    /** @return iterable<string, array{?AppSiteState, UserRole, string, bool}> */
    public static function answers(): iterable
    {
        yield 'nothing said: as before' => [null, UserRole::Editor, 'ungranted', true];
        yield 'off: not the editor' => [AppSiteState::Off, UserRole::Editor, 'granted', false];
        yield 'off: not the admin' => [AppSiteState::Off, UserRole::Admin, 'granted', false];
        yield 'off: still the owner' => [AppSiteState::Off, UserRole::Owner, 'ungranted', true];
        yield 'restricted: the granted editor' => [AppSiteState::Restricted, UserRole::Editor, 'granted', true];
        yield 'restricted: no other editor' => [AppSiteState::Restricted, UserRole::Editor, 'ungranted', false];
        yield 'restricted: the site\'s admin' => [AppSiteState::Restricted, UserRole::Admin, 'ungranted', true];
    }

    #[Test]
    #[DataProvider('answers')]
    public function every_door_gives_the_same_answer(?AppSiteState $state, UserRole $role, string $account, bool $open): void
    {
        $user = self::user($role, $account);
        AuthContextStore::setUser($user);
        $apps = $this->apps($state === null ? [] : ['Notes' => $state]);
        $access = $this->access($apps);

        self::assertSame(
            ['launcher' => $open, 'window' => $open, 'open windows' => $open, 'approve' => $open, 'gate' => $open, 'gate, a route outside the entry' => $open],
            [
                'launcher' => in_array('Notes', $this->offered($access), true),
                'window' => $access->opensEntry('/os/app/notes'),
                'open windows' => $this->listsWindow($access, '/os/app/notes'),
                'approve' => $this->approves($access, 'Notes'),
                'gate' => self::gateOpens($apps, NotesAppPayload::class, '/os/app/notes', $user),
                'gate, a route outside the entry' => self::gateOpens($apps, NotesSavePayload::class, '/os/notes', $user),
            ],
        );
    }

    /** Review, os#72: a form posts to platform-ui's route, so an open card still saved after the site turned Users off. */
    #[Test]
    #[DataProvider('userForms')]
    public function a_form_of_an_open_card_is_refused_once_users_is_off(UiFormSubmitActionInterface $form): void
    {
        AuthContextStore::setUser(self::user(UserRole::Admin, 'ungranted'));
        $answers = [];
        foreach ([null, AppSiteState::Off] as $state) {
            $users = $this->createMock(PlatformUserRepositoryInterface::class);
            $users->expects(self::exactly($state === null ? 1 : 0))->method('findById')->willReturn(null);
            (new \ReflectionProperty($form, 'users'))->setValue($form, $users);
            (new \ReflectionProperty($form, 'access'))->setValue($form, $this->access($this->apps($state === null ? [] : ['Users' => $state])));
            $answers[] = $form->handle(new UiFormSubmitActionContext(
                formInstanceId: 'f', actionName: $form->name(), dispatchId: 'd', values: [], fields: [],
                submitResult: UiFormSubmitResult::nothingToValidate(), props: ['userId' => 'm'],
            ))->message;
        }

        self::assertSame(['There is no such user.', 'Users is not open to your account.'], $answers);
    }

    /** @return iterable<string, array{UiFormSubmitActionInterface}> */
    public static function userForms(): iterable
    {
        yield 'save' => [new UserSaveAction()];
        yield 'reset link' => [new UserResetLinkAction()];
        yield 'a module\'s button' => [new UserExtensionAction()];
    }

    /** An app's tools go with it, a console command's too; other apps stay. */
    #[Test]
    public function an_app_that_is_off_takes_its_tools_along(): void
    {
        AuthContextStore::setUser(self::user(UserRole::Editor, 'ungranted'));
        $before = $this->offered($this->access($this->apps([])));
        $after = $this->offered($this->access($this->apps(['Calendar' => AppSiteState::Off])));

        $gone = array_values(array_diff($before, $after));
        sort($gone);
        self::assertSame(['Calendar', 'calendar-create', 'calendar-lookup'], $gone);
    }

    /** No answer of a site opens what the role does not. */
    #[Test]
    public function an_app_that_is_on_lifts_nobody(): void
    {
        AuthContextStore::setUser(self::user(UserRole::Member, 'granted'));
        $access = $this->access($this->apps(['Notes' => AppSiteState::On, 'Prompts' => AppSiteState::On]));
        self::assertSame(['Settings'], array_values(array_intersect(['Notes', 'Prompts', 'Settings'], $this->offered($access))));

        AuthContextStore::setUser(self::user(UserRole::Editor, 'granted'));
        self::assertSame(['Notes', 'Settings'], array_values(array_intersect(['Notes', 'Prompts', 'Settings'], $this->offered($access))));
        self::assertFalse($access->opensEntry('/os/app/prompts'));
    }

    /** With sign-in off the person at the machine is its owner: the gate read them as a guest and shut the terminal. */
    #[Test]
    public function the_person_at_a_desktop_without_sign_in_keeps_every_app(): void
    {
        AuthContextStore::clear();
        $apps = $this->apps(['Notes' => AppSiteState::Off]);
        $access = $this->access($apps, required: false);

        self::assertTrue($access->opensEntry('/os/app/terminal'));
        self::assertTrue($access->opensEntry('/os/app/notes'));
        self::assertTrue(self::gateOpens($apps, TerminalAppPayload::class, '/os/app/terminal', new OsDesktopPrincipal()));
        self::assertTrue(self::gateOpens($apps, NotesAppPayload::class, '/os/app/notes', new OsDesktopPrincipal()));
        self::assertFalse(self::gateOpens($apps, TerminalAppPayload::class, '/os/app/terminal', null), 'nobody is still nobody');

        // Review, os#72: someone who signed in there is themselves at the gate, and was offered what it refuses.
        $editor = self::user(UserRole::Editor, 'ungranted');
        AuthContextStore::setUser($editor);
        self::assertFalse(self::gateOpens($apps, NotesAppPayload::class, '/os/app/notes', $editor));
        self::assertFalse($access->opensEntry('/os/app/notes'));

        // And the assistant, whose scope there is unrestricted, ran the app's skills for them.
        self::assertFalse($this->approves($access, 'Notes', SkillScope::unrestricted()));
        AuthContextStore::setUser(self::user(UserRole::Owner, 'ungranted'));
        self::assertTrue($this->approves($access, 'Notes', SkillScope::unrestricted()));
        AuthContextStore::clear();
        self::assertTrue($this->approves($access, 'Notes', SkillScope::unrestricted()), 'the person at the machine');
    }

    /** @return list<string> */
    private function offered(OsConsoleAccess $access): array
    {
        $manifest = (new TenantSkillScope())->manifestFor(SkillScope::forTenant('museum'), SkillLoopRunner::OS_CHANNELS);

        return array_map(static fn (SkillEntry $skill): string => $skill->name, $access->narrow($manifest)->skills());
    }

    /** Every run resolves its skill in the runner's own manifest; one that is not there is refused by name. */
    private function approves(OsConsoleAccess $access, string $skill, ?SkillScope $scope = null): bool
    {
        $runner = $this->createWithDependencies(SkillLoopRunner::class, [...$this->osChat(), 'scopes' => new TenantSkillScope(), 'access' => $access]);
        $scope ??= SkillScope::forTenant('museum');
        $manifest = (new \ReflectionMethod($runner, 'manifest'))->invoke($runner, $scope);
        self::assertInstanceOf(ScopedSkillManifest::class, $manifest);
        if ($manifest->findSkill($skill) !== null) {
            return true;
        }
        $outcome = $runner->approveAndExecute('open it', $skill, [], $scope);
        self::assertSame([IntentDecision::Error, "Unknown skill '{$skill}' — rejected."], [$outcome->decision, $outcome->error]);

        return false;
    }

    private function listsWindow(OsConsoleAccess $access, string $entry): bool
    {
        $store = $this->createWithDependencies(OpenDialogStore::class, ['settings' => self::settings()]);
        $store->open('X', 'X', null, $entry);
        $handler = new DialogsListHandler();
        (new \ReflectionProperty($handler, 'dialogs'))->setValue($handler, $store);
        (new \ReflectionProperty($handler, 'access'))->setValue($handler, $access);
        $answer = json_decode((string) $handler->handle(new DialogsListPayload(), new ResourceResponse())->getContent(), true);
        self::assertIsArray($answer);
        self::assertIsArray($answer['dialogs'] ?? null);

        return $answer['dialogs'] !== [];
    }

    /** @param class-string $payload */
    private static function gateOpens(CurrentAppAccess $apps, string $payload, string $path, ?AuthenticatableInterface $principal): bool
    {
        $context = (new \ReflectionClass(RequestPipelineContext::class))->newInstanceWithoutConstructor();
        $route = new DiscoveredRoute(path: $path, methods: ['GET'], name: null, requestClass: $payload, responseClass: null, handlers: [], type: 'http', transport: null, produces: null, consumes: null, module: 'Os');
        (new \ReflectionProperty($context, 'route'))->setValue($context, $route);
        (new \ReflectionProperty($context, 'reRun'))->setValue($context, false);
        (new \ReflectionProperty($context, 'authResult'))->setValue($context, $principal === null ? null : new AuthResult(true, $principal));
        $gate = new AppAccessGate();
        (new \ReflectionProperty($gate, 'apps'))->setValue($gate, $apps);
        try {
            $gate->handle($context);
        } catch (AppClosedException) {
            return false;
        }

        return true;
    }

    /** @param array<string, AppSiteState> $states */
    private function apps(array $states): CurrentAppAccess
    {
        $site = new RequestSite();
        (new \ReflectionProperty($site, 'tenants'))->setValue($site, new class implements TenantContextStoreInterface {
            public function get(): TenantContextInterface { return $this->tryGet(); }
            public function tryGet(): TenantContextInterface
            {
                return new class implements TenantContextInterface {
                    public function getTenantId(): string { return 'museum'; }
                    public function isDefault(): bool { return false; }
                    public function getLayer(TenantLayerInterface $layer): ?TenantLayerValueInterface { return null; }
                    public function hasLayer(TenantLayerInterface $layer): bool { return false; }
                };
            }
            public function set(TenantContextInterface $context): void {}
            public function clear(): void {}
        });
        $apps = new CurrentAppAccess();
        (new \ReflectionProperty($apps, 'site'))->setValue($apps, $site);
        (new \ReflectionProperty($apps, 'access'))->setValue($apps, new class ($states) implements AppAccessInterface {
            /** @param array<string, AppSiteState> $states */
            public function __construct(private array $states) {}
            public function siteState(string $app, string $tenantId): ?AppSiteState { return $tenantId === 'museum' ? $this->states[$app] ?? null : null; }
            public function granted(string $app, string $tenantId, string $accountId): bool { return $tenantId === 'museum' && $accountId === 'granted'; }
        });

        return $apps;
    }

    private function access(CurrentAppAccess $apps, bool $required = true): OsConsoleAccess
    {
        $routes = $this->createMock(AttributeDiscovery::class);
        $served = [];
        foreach (['notes' => NotesAppPayload::class, 'prompts' => \Semitexa\Os\Application\Payload\Request\PromptsAppPayload::class, 'terminal' => TerminalAppPayload::class, 'users' => \Semitexa\Os\Application\Payload\Request\UsersAppPayload::class] as $name => $class) {
            $served['/os/app/' . $name] = ['class' => $class, 'path' => '/os/app/' . $name];
        }
        $routes->method('findRoute')->willReturnCallback(static fn (string $path): ?array => $served[$path] ?? null);
        $routes->method('getRoutes')->willReturn(array_values($served));

        return $this->createWithDependencies(OsConsoleAccess::class, [
            'policy' => $required
                ? $this->createWithDependencies(OsAuthPolicy::class, ['authFlag' => '1'])
                : $this->createWithDependencies(OsAuthPolicy::class, ['windowMode' => WindowMode::Os, 'authFlag' => '']),
            'routes' => $routes,
            'apps' => $apps,
        ]);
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

    private static function user(UserRole $role, string $id): UserPrincipal
    {
        return new UserPrincipal(new PlatformUser(id: $id, email: $id . '@example.test', passwordHash: 'x', tenantId: $role === UserRole::Owner ? '' : 'museum', role: $role));
    }
}
