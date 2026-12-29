<?php

declare(strict_types=1);

namespace Semitexa\Os\Tests\Unit\Service;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Auth\Context\AuthContextStore;
use Semitexa\Core\Auth\AuthenticatableInterface;
use Semitexa\Core\Auth\Event\UserDisabled;
use Semitexa\Core\Event\EventDispatcherInterface;
use Semitexa\Core\Log\LoggerInterface;
use Semitexa\Core\Log\StaticLoggerBridge;
use Semitexa\Os\Application\Handler\PayloadHandler\UsersAppHandler;
use Semitexa\Os\Application\Payload\Request\UsersAppPayload;
use Semitexa\Os\Application\Payload\Request\UsersFeed;
use Semitexa\Os\Application\Resource\Response\UsersAppResource;
use Semitexa\Os\Application\Service\OsConsoleAccess;
use Semitexa\Os\Application\Service\UsersExtensions;
use Semitexa\Os\Application\Ui\Form\UserExtensionAction;
use Semitexa\Os\Domain\Contract\Users\UserCardActionInterface;
use Semitexa\Os\Domain\Contract\Users\UserCardSectionInterface;
use Semitexa\PlatformUi\Domain\Model\Event\UiFormSubmitActionResult;
use Semitexa\Os\Application\Ui\Form\UserResetLinkAction;
use Semitexa\Os\Application\Ui\Form\UserSaveAction;
use Semitexa\Os\Domain\Contract\OsStaffSurfaceInterface;
use Semitexa\Os\Pipeline\OsAdminGate;
use Semitexa\Orm\Domain\Model\ConnectionConfig;
use Semitexa\Orm\Application\Service\Uuid7;
use Semitexa\Orm\Exception\StaleAggregateException;
use Semitexa\Orm\Exception\DeadlockException;
use Semitexa\Orm\OrmManager;
use Semitexa\Platform\User\Application\Service\AccountEmail;
use Semitexa\Platform\User\Application\Service\ActingAsUser;
use Semitexa\Platform\User\Application\Service\DisabledAccount;
use Semitexa\Platform\User\Application\Service\PasswordResetTokenStore;
use Semitexa\Platform\User\Application\Service\SecurityJournal;
use Semitexa\Platform\User\Application\Service\SignInRegistry;
use Semitexa\Platform\User\Auth\UserPrincipal;
use Semitexa\Platform\User\Domain\Enum\SignInState;
use Semitexa\Platform\User\Domain\Contract\PlatformUserRepositoryInterface;
use Semitexa\Platform\User\Domain\Enum\UserRole;
use Semitexa\Platform\User\Domain\Enum\UserStatus;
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
    private mixed $extensionsBefore = null;

    /** @var array<string, PlatformUser> */
    private array $users = [];

    /** @var list<PlatformUser> */
    private array $updated = [];

    private OrmManager $orm;

    /** A write of this status finds the row changed. */
    private ?UserStatus $stale = null;

    /** @var list<PlatformUser> each ends one write that switches off, and is the account as it stands then, all taken back */
    private array $deadlocks = [];

    /** @var list<array{object, ?UserStatus}> what the packages that keep something for an account were told, and its status by then */
    private array $told = [];

    /** One of those packages cannot end what it keeps. */
    private bool $kept = false;

    protected function setUp(): void
    {
        $this->orm = new OrmManager(config: new ConnectionConfig(driver: 'sqlite', sqliteMemory: true));
        $this->orm->getAdapter()->execute('CREATE TABLE platform_user_sign_in (handle_hash CHAR(64) PRIMARY KEY, id CHAR(32) NOT NULL, user_id VARCHAR(36) NOT NULL, tenant_id VARCHAR(64) NOT NULL, credential_version INT NOT NULL,
            started_at DATETIME NOT NULL, last_seen_at DATETIME NOT NULL, client VARCHAR(64) NOT NULL, ended_at DATETIME NULL, ended_reason VARCHAR(32) NULL)');
        $this->orm->getAdapter()->execute('CREATE TABLE platform_user_act (id CHAR(32) PRIMARY KEY, actor_id VARCHAR(36) NOT NULL DEFAULT "", target_id VARCHAR(36) NOT NULL, ends_at DATETIME NOT NULL, ended_at DATETIME NULL, ended_reason VARCHAR(32) NULL)');
        $this->orm->getAdapter()->execute('CREATE TABLE platform_user_security_event (id CHAR(32) PRIMARY KEY, user_id VARCHAR(36) NOT NULL, tenant_id VARCHAR(64) NOT NULL,
            kind VARCHAR(32) NOT NULL, at DATETIME NOT NULL, client VARCHAR(64) NOT NULL, detail VARCHAR(1024) NOT NULL)');
        $this->userBefore = AuthContextStore::getUser();
        $this->extensionsBefore = (new \ReflectionProperty(UsersExtensions::class, 'factories'))->getValue();
        UsersExtensions::reset();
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
        $this->orm->shutdown();
        (new \ReflectionProperty(UsersExtensions::class, 'factories'))->setValue(null, $this->extensionsBefore);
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

    #[Test]
    public function a_module_adds_a_section_and_an_action_and_a_failing_section_breaks_nothing(): void
    {
        UsersExtensions::add(new PlanExtension());
        UsersExtensions::add(new BrokenSection());
        $this->signIn('o');

        $context = $this->card('m')->getRenderContext();
        self::assertSame(
            [['title' => 'Plan', 'html' => '<p>Plan of m</p>', 'failed' => false], ['title' => 'Broken', 'html' => null, 'failed' => true]],
            $context['sections'] ?? null,
        );
        self::assertSame([['name' => 'plan.reset', 'label' => 'Reset the plan', 'confirm' => 'Reset it?']], $context['actions'] ?? null);

        $run = $this->action(new UserExtensionAction())->handle(self::context([], 'm', ['userAction' => 'plan.reset']));
        self::assertTrue($run->accepted);
        self::assertSame('Plan of m reset.', $run->message);

        $this->signIn('a');
        self::assertSame([], $this->card('m')->getRenderContext()['actions'] ?? null, 'the action offers itself to owners only');
        self::assertFalse($this->action(new UserExtensionAction())->handle(self::context([], 'm', ['userAction' => 'plan.reset']))->accepted, 'and run() is asked again');
        self::assertFalse($this->action(new UserExtensionAction())->handle(self::context([], 'c', ['userAction' => 'plan.reset']))->accepted, 'nor on a user they do not see');
    }

    #[Test]
    public function a_module_column_is_shown_only_and_filled_once_per_page(): void
    {
        $column = new PlanColumn();
        UsersExtensions::add($column);
        $feed = new UsersFeed();

        $plan = null;
        foreach ($feed->fields() as $field) {
            if ($field->name === 'plan') {
                $plan = $field;
            }
        }
        self::assertNotNull($plan);
        self::assertFalse($plan->sortable || $plan->filterable || $plan->searchable, 'no column of platform_user holds it');

        $models = [self::model('m'), self::model('c')];
        $rows = [];
        foreach ($models as $model) {
            $rows[] = $feed->row($model, new \Semitexa\PlatformUi\Application\Service\Field\UiFieldSet($feed->fields()));
        }
        $rows = $feed->completeRows($models, $rows);

        self::assertSame(1, $column->calls);
        self::assertSame(['Pro', null], array_column($rows, 'plan'));
        self::assertSame(['m@example.test', 'c@example.test'], array_column($rows, 'email'));
    }

    /** Review, os#72: one module's fault took the whole grid or card. */
    #[Test]
    public function an_extension_that_cannot_be_built_or_read_takes_nothing_else_down(): void
    {
        UsersExtensions::discover([UnbuildableExtension::class, NamelessColumn::class], static fn (string $class): object => $class === UnbuildableExtension::class ? throw new \RuntimeException('not in the container') : new $class());
        UsersExtensions::add(new PlanColumn());
        UsersExtensions::add(new PlanExtension());
        $this->signIn('o');

        $feed = new UsersFeed();
        $names = array_map(static fn ($field): string => $field->name, $feed->fields());
        self::assertSame(['id', 'email', 'displayName', 'role', 'status', 'tenantId', 'lastLoginAt', 'createdAt', 'plan'], $names);
        self::assertSame([['email' => 'm@example.test', 'plan' => 'Pro']], $feed->completeRows([self::model('m')], [['email' => 'm@example.test']]));

        $context = $this->card('m')->getRenderContext();
        self::assertSame(['Plan'], array_column((array) ($context['sections'] ?? null), 'title'));
        self::assertSame(['plan.reset'], array_column((array) ($context['actions'] ?? null), 'name'));
        self::assertTrue($this->action(new UserExtensionAction())->handle(self::context([], 'm', ['userAction' => 'plan.reset']))->accepted);
    }

    /** Review, os#72: a card opened before an account was disabled turned it on again when only the name was saved. */
    #[Test]
    public function an_old_card_does_not_undo_a_role_or_status_changed_since(): void
    {
        $this->signIn('a');
        $save = $this->action(new UserSaveAction());
        $values = ['displayName' => 'Mia', 'role' => 'member', 'status' => 'disabled'];
        self::assertSame('/os/app/users?ref=m', $save->handle(self::context($values, 'm'))->redirectTo, 'the card shows the new status');

        $old = $save->handle(self::context(['displayName' => 'Mo', 'status' => 'active'] + $values, 'm'));
        self::assertSame([false, 'Not saved: the role or status was changed since this card was opened. Reopen the card and try again.'], [$old->accepted, $old->message]);
        self::assertSame(['Mia', UserStatus::Disabled], [$this->users['m']->getDisplayName(), $this->users['m']->getStatus()]);

        self::assertTrue($save->handle(self::context(['status' => 'active'] + $values, 'm', ['shownStatus' => 'disabled']))->accepted, 'a card that showed it may');
        self::assertSame(UserStatus::Active, $this->users['m']->getStatus());
    }

    /**
     * tk-users-app-disable-ends-sessions: a session unused while the account was off was live again after it was let back in.
     * So were its access tokens and agents, which semitexa/api revokes on the event (tk-disabled-account-loses-its-tokens-for-good).
     */
    #[Test]
    public function changing_the_status_ends_all_the_account_was_given(): void
    {
        $registry = new SignInRegistry();
        (new \ReflectionProperty($registry, 'orm'))->setValue($registry, $this->orm);
        $now = new \DateTimeImmutable();
        $open = function (string $act) use ($registry, $now): string {
            $this->orm->getAdapter()->execute('INSERT INTO platform_user_act (id, target_id, ends_at) VALUES (:id, :user, :ends)', ['id' => $act, 'user' => 'm', 'ends' => '2999-01-01 00:00:00']);

            return $registry->open($this->users['m'], 'Firefox on Linux', 3600, $now);
        };
        $this->signIn('a');
        $save = $this->action(new UserSaveAction());
        $values = ['displayName' => 'M', 'role' => 'member', 'status' => 'disabled'];

        $before = $open('act1');
        self::assertTrue($save->handle(self::context(['displayName' => 'Mo', 'status' => 'active'] + $values, 'm'))->accepted);
        self::assertSame([SignInState::Live, []], [$registry->check($before, $this->users['m'], 3600, $now), $this->told], 'a new name ends nothing');

        self::assertTrue($save->handle(self::context($values, 'm'))->accepted);
        self::assertSame(SignInState::None, $registry->check($before, $this->users['m'], 3600, $now));
        self::assertEquals([[new UserDisabled('m', 'museum'), UserStatus::Disabled]], $this->told);

        // Disabled some other way, which ended nothing: letting the account in again does.
        $between = $open('act2');
        self::assertTrue($save->handle(self::context(['status' => 'active'] + $values, 'm', ['shownStatus' => 'disabled']))->accepted);
        self::assertSame(SignInState::None, $registry->check($between, $this->users['m'], 3600, $now));
        self::assertSame(
            [['act1', 'disabled'], ['act2', 'disabled']],
            array_map(static fn (array $r): array => [$r['id'], $r['ended_reason']], $this->orm->getAdapter()->execute('SELECT id, ended_reason FROM platform_user_act ORDER BY id')->fetchAll()),
        );
        self::assertEquals([new UserDisabled('m', 'museum'), UserStatus::Disabled], $this->told[1] ?? null, 'again, while it is still off');
        self::assertCount(2, $this->told);
        self::assertSame(
            [['m', 'disabled', '{"sessions_ended":1,"by":"a","name":"A"}']],
            array_map(static fn (array $r): array => [$r['user_id'], $r['kind'], $r['detail']], $this->orm->getAdapter()->execute('SELECT user_id, kind, detail FROM platform_user_security_event')->fetchAll()),
            'its journal has the switching off, who did it, and once',
        );
    }

    /** Off is off, whatever could not be ended: its status refuses it. In, it would be refused by nothing. */
    #[Test]
    public function an_account_whose_tokens_cannot_be_ended_is_switched_off_and_not_let_in(): void
    {
        $this->signIn('a');
        $save = $this->action(new UserSaveAction());
        $values = ['displayName' => 'M', 'role' => 'member', 'status' => 'disabled'];
        $in = self::context(['displayName' => 'Mia', 'status' => 'active'] + $values, 'm', ['shownStatus' => 'disabled']);
        $this->kept = true;
        $logged = [];
        $logger = $this->createMock(LoggerInterface::class);
        $logger->method('error')->willReturnCallback(static function (string $message, array $context = []) use (&$logged): void {
            $logged[] = $context['error'] ?? null;
        });
        $bridge = new \ReflectionProperty(StaticLoggerBridge::class, 'logger');
        $before = $bridge->getValue();
        StaticLoggerBridge::set($logger);

        try {
            $off = $save->handle(self::context($values, 'm'));
            $refused = $save->handle($in);
        } finally {
            $bridge->setValue(null, $before);
        }

        self::assertSame([true, 'Saved.', array_fill(0, 2, 'RuntimeException: a token could not be revoked')], [$off->accepted, $off->message, $logged]);
        self::assertSame([false, 'Not saved: what the account had before could not all be ended, so it is not let in. Try again; the log says why.'], [$refused->accepted, $refused->message]);
        self::assertSame(['M', UserStatus::Disabled], [$this->users['m']->getDisplayName(), $this->users['m']->getStatus()]);
        self::assertCount(1, $this->updated, 'the name was not saved either');

        $this->kept = false;
        self::assertTrue($save->handle($in)->accepted);
        self::assertSame(['Mia', UserStatus::Active], [$this->users['m']->getDisplayName(), $this->users['m']->getStatus()]);
    }

    /** tk-user-email-change: an account made with a stand-in address gets the person's own. */
    #[Test]
    public function an_email_is_changed_for_someone_else_and_told_in_their_journal(): void
    {
        $id = $this->anna();
        $this->signIn('a');
        $save = $this->action(new UserSaveAction());
        $values = ['displayName' => 'Anna K.', 'email' => ' Anna@Museum.test', 'role' => 'member', 'status' => 'active'];
        $shown = ['shownEmail' => 'anna@clients.invalid'];

        self::assertFalse($save->handle(self::context($values, $id))->accepted, 'a card that showed another email');
        $wrong = $save->handle(self::context(['email' => 'nobody'] + $values, $id, $shown));
        self::assertSame(['email' => 'This is not an email address.'], $wrong->fieldErrors);
        self::assertSame([], $this->updated);

        $saved = $save->handle(self::context($values, $id, $shown));
        self::assertSame([true, '/os/app/users?ref=' . $id], [$saved->accepted, $saved->redirectTo]);
        self::assertCount(1, $this->updated, 'the name and the email in one write');
        self::assertSame(['Anna K.', 'anna@museum.test'], [$this->users[$id]->getDisplayName(), $this->users[$id]->getEmail()]);
        $told = $this->orm->getAdapter()->execute('SELECT kind, detail FROM platform_user_security_event')->fetchAll();
        self::assertSame([['kind' => 'email_changed', 'detail' => '{"from":"anna@clients.invalid","to":"anna@museum.test","by":"a"}']], $told);

        // A status is a write of its own after the email (AccountEmail stores none), and one refused email leaves it unsaved.
        $off = ['email' => 'anna@second.test', 'status' => 'disabled'] + $values;
        $card = ['shownEmail' => 'anna@museum.test', 'shownStatus' => 'active'];
        self::assertFalse($save->handle(self::context(['email' => 'nobody'] + $off, $id, $card))->accepted);
        self::assertSame(UserStatus::Active, $this->users[$id]->getStatus());
        self::assertTrue($save->handle(self::context($off, $id, $card))->accepted);
        self::assertSame(['anna@second.test', UserStatus::Disabled], [$this->users[$id]->getEmail(), $this->users[$id]->getStatus()]);
        self::assertCount(3, $this->updated);

        // Someone writes the row between the two: the email goes back with the status.
        $this->stale = UserStatus::Active;
        $late = $save->handle(self::context(['email' => 'anna@third.test'] + $values, $id, ['shownEmail' => 'anna@second.test', 'shownStatus' => 'disabled']));
        $this->stale = null;
        self::assertStringStartsWith('Someone changed this user meanwhile', $late->message);
        $emails = $this->orm->getAdapter()->execute("SELECT detail FROM platform_user_security_event WHERE kind = 'email_changed' ORDER BY at, id")->fetchAll();
        self::assertCount(2, $emails, 'the two that were saved');
        self::assertSame([], array_filter($emails, static fn (array $e): bool => str_contains(json_encode($e, JSON_THROW_ON_ERROR), 'third')));
        $this->users[$id] = $this->users[$id]->withEmail('anna@second.test');
        $this->updated = array_slice($this->updated, 0, 3);

        $own = $save->handle(self::context(['displayName' => 'A', 'email' => 'me@elsewhere.test', 'role' => 'admin', 'status' => 'active'], 'a', ['shownEmail' => $this->users['a']->getEmail()]));
        self::assertStringStartsWith('Your own email is changed by another administrator', $own->fieldErrors['email'] ?? '');
        self::assertCount(3, $this->updated);
    }

    /** Of two accounts stored at once the database may end one save: it is run again, the email as well as the status. */
    #[Test]
    public function an_email_and_a_status_the_database_ended_for_another_save_are_saved_again(): void
    {
        $id = $this->anna();
        $before = $this->users[$id];
        $this->signIn('a');
        $save = $this->action(new UserSaveAction());
        $off = self::context(['displayName' => 'Anna', 'email' => 'anna@museum.test', 'role' => 'member', 'status' => 'disabled'], $id, ['shownEmail' => 'anna@clients.invalid']);
        $emails = fn (): array => $this->orm->getAdapter()->execute("SELECT detail FROM platform_user_security_event WHERE kind = 'email_changed'")->fetchAll();

        $this->deadlocks = array_fill(0, 3, $before);
        try {
            $save->handle($off);
            self::fail('ended every time it is no save');
        } catch (DeadlockException) {
            self::assertSame([[], $before, []], [$this->deadlocks, $this->users[$id], $emails()], 'tried three times, and nothing of it is left');
        }

        $this->deadlocks = [$before, $before];
        self::assertTrue($save->handle($off)->accepted);
        self::assertSame([], $this->deadlocks);
        self::assertSame(['anna@museum.test', UserStatus::Disabled], [$this->users[$id]->getEmail(), $this->users[$id]->getStatus()]);
        self::assertSame([['detail' => '{"from":"anna@clients.invalid","to":"anna@museum.test","by":"a"}']], $emails(), 'told once');
    }

    /** Review, os#72: the form knew only active and disabled, so an unconfirmed account could not be renamed. */
    #[Test]
    public function an_unconfirmed_account_is_renamed_and_stays_unconfirmed(): void
    {
        $this->users['p'] = new PlatformUser(id: 'p', email: 'p@example.test', passwordHash: 'x', displayName: 'P', tenantId: 'museum', role: UserRole::Member, status: UserStatus::Pending);
        $this->signIn('a');
        $save = $this->action(new UserSaveAction());

        $required = [];
        foreach ($save->fields() as $field) {
            $required[$field->name] = $field->required;
        }
        self::assertSame(['displayName' => false, 'email' => false, 'role' => true, 'status' => false], $required);

        self::assertTrue($save->handle(self::context(['displayName' => 'Pia', 'role' => 'member'], 'p'))->accepted);
        self::assertSame(['Pia', UserStatus::Pending], [$this->users['p']->getDisplayName(), $this->users['p']->getStatus()]);

        $link = $this->action(new UserResetLinkAction())->handle(self::context([], 'p'));
        self::assertSame([false, 'No link is sent to an account that cannot sign in: make it active first.'], [$link->accepted, $link->message]);
    }

    private static function model(string $id): \Semitexa\Platform\User\Application\Db\MySQL\Model\PlatformUserResourceModel
    {
        return new \Semitexa\Platform\User\Application\Db\MySQL\Model\PlatformUserResourceModel(
            id: $id, email: $id . '@example.test', passwordHash: 'x', displayName: '', tenantId: 'museum', role: 'member', status: 'active',
            createdAt: new \DateTimeImmutable('2026-12-01'), updatedAt: null, lastLoginAt: null, failedAttempts: 0, lockedUntil: null,
        );
    }

    private function card(string $id): UsersAppResource
    {
        $handler = new UsersAppHandler();
        (new \ReflectionProperty($handler, 'users'))->setValue($handler, $this->repository());
        $payload = new UsersAppPayload();
        $payload->setRef($id);

        return $handler->handle($payload, new UsersAppResource());
    }

    /** An account whose email may be changed: the row its journal and its reset links are kept by. */
    private function anna(): string
    {
        foreach ([
            'CREATE TABLE platform_user (id BLOB PRIMARY KEY, tenant_id VARCHAR(64) NOT NULL, status VARCHAR(16) NOT NULL DEFAULT "active")',
            'CREATE TABLE platform_user_password_reset (token_hash CHAR(64) PRIMARY KEY, user_id VARCHAR(36) NOT NULL, used_at DATETIME NULL)',
        ] as $sql) {
            $this->orm->getAdapter()->execute($sql);
        }
        $id = '01900000-0000-7000-8000-00000000000a';
        $this->orm->getAdapter()->execute("INSERT INTO platform_user (id, tenant_id) VALUES (:id, 'museum')", ['id' => Uuid7::toBytes($id)]);
        $this->users[$id] = new PlatformUser(id: $id, email: 'anna@clients.invalid', passwordHash: 'x', displayName: 'Anna', tenantId: 'museum', role: UserRole::Member);

        return $id;
    }

    /**
     * @template T of object
     * @param T $action
     * @return T
     */
    private function action(object $action): object
    {
        (new \ReflectionProperty($action, 'users'))->setValue($action, $this->repository());
        (new \ReflectionProperty($action, 'access'))->setValue($action, new OsConsoleAccess());
        if ($action instanceof UserSaveAction) {
            $disabled = new DisabledAccount();
            foreach (['signIns' => new SignInRegistry(), 'acting' => new ActingAsUser(), 'journal' => new SecurityJournal()] as $property => $service) {
                (new \ReflectionProperty($service, 'orm'))->setValue($service, $this->orm);
                (new \ReflectionProperty($disabled, $property))->setValue($disabled, $service);
            }
            $events = $this->createStub(EventDispatcherInterface::class);
            $events->method('dispatch')->willReturnCallback(function (object $event): void {
                $this->told[] = [$event, $event instanceof UserDisabled ? $this->users[$event->userId]->getStatus() : null];
                if ($this->kept) {
                    throw new \RuntimeException('a token could not be revoked');
                }
            });
            (new \ReflectionProperty($disabled, 'events'))->setValue($disabled, $events);
            (new \ReflectionProperty($action, 'disabled'))->setValue($action, $disabled);
            $emails = new AccountEmail();
            foreach (['resets' => new PasswordResetTokenStore(), 'journal' => new SecurityJournal()] as $property => $service) {
                (new \ReflectionProperty($service, 'orm'))->setValue($service, $this->orm);
                (new \ReflectionProperty($emails, $property))->setValue($emails, $service);
            }
            (new \ReflectionProperty($emails, 'orm'))->setValue($emails, $this->orm);
            (new \ReflectionProperty($emails, 'users'))->setValue($emails, $this->repository());
            (new \ReflectionProperty($action, 'emails'))->setValue($action, $emails);
            (new \ReflectionProperty($action, 'orm'))->setValue($action, $this->orm);
        }

        return $action;
    }

    /**
     * @param array<string, scalar|null> $values
     * @param array<string, string> $props
     */
    private static function context(array $values, string $userId, array $props = []): UiFormSubmitActionContext
    {
        return new UiFormSubmitActionContext(
            formInstanceId: 'f',
            actionName: 'a',
            dispatchId: 'd',
            values: $values,
            fields: [],
            submitResult: UiFormSubmitResult::nothingToValidate(),
            props: ['userId' => $userId] + $props + ['shownRole' => 'member', 'shownStatus' => 'active'],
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
        if ($this->stale !== null && $user->getStatus() === $this->stale) {
            throw new StaleAggregateException('changed meanwhile');
        }
        if ($user->getStatus() === UserStatus::Disabled && $this->deadlocks !== []) {
            $this->users[$user->getId()] = array_shift($this->deadlocks);
            throw new DeadlockException('Deadlock found when trying to get lock');
        }
        $this->updated[] = $user;
        $this->users[$user->getId()] = $user;
    }
}

/** A module's section and owner-only action, as a product would add them. */
final class PlanExtension implements UserCardSectionInterface, UserCardActionInterface
{
    public function title(): string { return 'Plan'; }
    public function render(PlatformUser $user, UserPrincipal $visitor): ?string { return '<p>Plan of ' . htmlspecialchars($user->getId()) . '</p>'; }
    public function name(): string { return 'plan.reset'; }
    public function label(): string { return 'Reset the plan'; }
    public function confirm(): ?string { return 'Reset it?'; }
    public function offers(PlatformUser $user, UserPrincipal $visitor): bool { return $visitor->isOwner(); }
    public function run(PlatformUser $user, UserPrincipal $visitor): UiFormSubmitActionResult { return UiFormSubmitActionResult::accepted('Plan of ' . $user->getId() . ' reset.'); }
}

#[\Semitexa\Os\Attribute\AsUsersExtension]
final class UnbuildableExtension implements \Semitexa\Os\Domain\Contract\Users\UsersColumnInterface, UserCardSectionInterface, UserCardActionInterface
{
    public function column(): \Semitexa\PlatformUi\Domain\Model\Field\UiField { return \Semitexa\PlatformUi\Domain\Model\Field\Field::text('never'); }
    public function values(array $userIds): array { return []; }
    public function title(): string { return 'Never'; }
    public function render(PlatformUser $user, UserPrincipal $visitor): ?string { return 'never'; }
    public function name(): string { return 'never'; }
    public function label(): string { return 'Never'; }
    public function confirm(): ?string { return null; }
    public function offers(PlatformUser $user, UserPrincipal $visitor): bool { return true; }
    public function run(PlatformUser $user, UserPrincipal $visitor): UiFormSubmitActionResult { return UiFormSubmitActionResult::accepted('never'); }
}

#[\Semitexa\Os\Attribute\AsUsersExtension]
final class NamelessColumn implements \Semitexa\Os\Domain\Contract\Users\UsersColumnInterface
{
    public function column(): \Semitexa\PlatformUi\Domain\Model\Field\UiField { throw new \RuntimeException('no field'); }
    public function values(array $userIds): array { return []; }
}

final class BrokenSection implements UserCardSectionInterface
{
    public function title(): string { return 'Broken'; }
    public function render(PlatformUser $user, UserPrincipal $visitor): ?string { throw new \RuntimeException('down'); }
}

final class PlanColumn implements \Semitexa\Os\Domain\Contract\Users\UsersColumnInterface
{
    public int $calls = 0;

    public function column(): \Semitexa\PlatformUi\Domain\Model\Field\UiField { return \Semitexa\PlatformUi\Domain\Model\Field\Field::text('plan')->sortable(); }

    public function values(array $userIds): array
    {
        $this->calls++;

        return array_intersect_key(['m' => 'Pro'], array_flip($userIds));
    }
}
