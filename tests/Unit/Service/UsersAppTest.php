<?php

declare(strict_types=1);

namespace Semitexa\Os\Tests\Unit\Service;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Auth\Context\AuthContextStore;
use Semitexa\Core\Auth\AuthenticatableInterface;
use Semitexa\Os\Application\Handler\PayloadHandler\UsersAppHandler;
use Semitexa\Os\Application\Payload\Request\UsersAppPayload;
use Semitexa\Os\Application\Payload\Request\UsersFeed;
use Semitexa\Os\Application\Resource\Response\UsersAppResource;
use Semitexa\Os\Application\Ui\Form\UserResetLinkAction;
use Semitexa\Os\Application\Ui\Form\UserSaveAction;
use Semitexa\Os\Domain\Contract\OsStaffSurfaceInterface;
use Semitexa\Os\Pipeline\OsAdminGate;
use Semitexa\Platform\User\Auth\UserPrincipal;
use Semitexa\Platform\User\Domain\Contract\PlatformUserRepositoryInterface;
use Semitexa\Platform\User\Domain\Enum\UserRole;
use Semitexa\Platform\User\Domain\Model\PlatformUser;
use Semitexa\PlatformUi\Domain\Model\Event\UiFormSubmitActionContext;
use Semitexa\PlatformUi\Domain\Model\Event\UiFormSubmitResult;

/**
 * The Users app (ep-os-users-app): an owner and an admin open it, an editor
 * and a member do not; a card is shown only to someone who may see that user,
 * and a save is asked platform-user's rule again, whatever the page showed.
 */
final class UsersAppTest extends TestCase
{
    private ?AuthenticatableInterface $userBefore = null;

    /** @var array<string, PlatformUser> */
    private array $users = [];

    /** @var list<PlatformUser> */
    private array $updated = [];

    protected function setUp(): void
    {
        $this->userBefore = AuthContextStore::getUser();
        foreach ([
            ['o', '', UserRole::Owner],
            ['a', 'museum', UserRole::Admin],
            ['m', 'museum', UserRole::Member],
            ['c', 'clinic', UserRole::Member],
        ] as [$id, $site, $role]) {
            $this->users[$id] = new PlatformUser(id: $id, email: $id . '@example.test', passwordHash: 'x', displayName: strtoupper($id), tenantId: $site, role: $role);
        }
    }

    protected function tearDown(): void
    {
        AuthContextStore::clear();
        if ($this->userBefore !== null) {
            AuthContextStore::setUser($this->userBefore);
        }
    }

    #[Test]
    public function only_an_owner_or_an_admin_opens_the_window_and_its_rows(): void
    {
        foreach ([UsersAppPayload::class, UsersFeed::class] as $surface) {
            self::assertTrue(is_a($surface, OsStaffSurfaceInterface::class, true), $surface);
            self::assertTrue(OsAdminGate::roleOpens(UserRole::Owner, $surface));
            self::assertTrue(OsAdminGate::roleOpens(UserRole::Admin, $surface));
            self::assertFalse(OsAdminGate::roleOpens(UserRole::Editor, $surface));
            self::assertFalse(OsAdminGate::roleOpens(UserRole::Member, $surface));
        }
    }

    #[Test]
    public function a_card_of_a_user_the_visitor_may_not_see_answers_404(): void
    {
        $this->signIn('a');

        $own = $this->card('m');
        self::assertSame(200, $own->getStatusCode());

        $other = $this->card('c');
        self::assertSame(404, $other->getStatusCode(), 'another site\'s user is not confirmed to exist');
        self::assertSame(404, $this->card('o')->getStatusCode(), 'nor is an owner');
        self::assertSame(404, $this->card('nobody')->getStatusCode());
    }

    #[Test]
    public function a_save_is_asked_the_rule_again_and_writes_only_what_changed(): void
    {
        $this->signIn('a');
        $save = $this->action(new UserSaveAction());

        $raised = $save->handle(self::context(['displayName' => 'M', 'role' => 'owner', 'status' => 'active'], 'm'));
        self::assertFalse($raised->accepted);
        self::assertSame(['role' => 'You cannot give a role above your own.'], $raised->fieldErrors);

        self::assertFalse($save->handle(self::context(['displayName' => 'C', 'role' => 'member', 'status' => 'active'], 'c'))->accepted, 'another site\'s user');

        $renamed = $save->handle(self::context(['displayName' => 'Mia', 'role' => 'member', 'status' => 'disabled'], 'm'));
        self::assertTrue($renamed->accepted);
        self::assertCount(1, $this->updated);
        self::assertSame('Mia', $this->updated[0]->getDisplayName());
        self::assertSame('disabled', $this->updated[0]->getStatus()->value);

        $this->signIn('m');
        self::assertFalse($save->handle(self::context(['displayName' => 'x', 'role' => 'member', 'status' => 'active'], 'm'))->accepted, 'a member changes nobody');
        self::assertFalse($this->action(new UserResetLinkAction())->handle(self::context([], 'm'))->accepted);
        self::assertCount(1, $this->updated);
    }

    private function card(string $id): UsersAppResource
    {
        $handler = new UsersAppHandler();
        (new \ReflectionProperty($handler, 'users'))->setValue($handler, $this->repository());
        $payload = new UsersAppPayload();
        $payload->setRef($id);

        return $handler->handle($payload, new UsersAppResource());
    }

    /**
     * @template T of object
     * @param T $action
     * @return T
     */
    private function action(object $action): object
    {
        (new \ReflectionProperty($action, 'users'))->setValue($action, $this->repository());

        return $action;
    }

    /** @param array<string, scalar|null> $values */
    private static function context(array $values, string $userId): UiFormSubmitActionContext
    {
        return new UiFormSubmitActionContext(
            formInstanceId: 'f',
            actionName: 'a',
            dispatchId: 'd',
            values: $values,
            fields: [],
            submitResult: UiFormSubmitResult::nothingToValidate(),
            props: ['userId' => $userId],
        );
    }

    private function signIn(string $id): void
    {
        AuthContextStore::setUser(new UserPrincipal($this->users[$id]));
    }

    private function repository(): PlatformUserRepositoryInterface
    {
        $test = $this;

        return new class ($test) implements PlatformUserRepositoryInterface {
            public function __construct(private UsersAppTest $test) {}
            public function findById(string $id): ?PlatformUser { return $this->test->user($id); }
            public function findByEmail(string $email, ?string $tenantId = null): ?PlatformUser { return null; }
            public function findAll(?string $tenantId = null, bool $includeDisabled = false): array { return []; }
            public function save(PlatformUser $user): void {}
            public function update(PlatformUser $user): void { $this->test->record($user); }
            public function delete(string $id): void {}
        };
    }

    /** @internal for the repository double */
    public function user(string $id): ?PlatformUser
    {
        return $this->users[$id] ?? null;
    }

    /** @internal for the repository double */
    public function record(PlatformUser $user): void
    {
        $this->updated[] = $user;
        $this->users[$user->getId()] = $user;
    }
}
