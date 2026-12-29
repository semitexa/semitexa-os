<?php

declare(strict_types=1);

namespace Semitexa\Os\Tests\Unit\Auth;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Api\Application\Db\MySQL\Repository\MachineCredentialRepository;
use Semitexa\Api\Application\Service\Credential\MachineCredentialIssuer;
use Semitexa\Api\Domain\Model\MachineCredential;
use Semitexa\Auth\Context\AuthContextStore;
use Semitexa\Core\Auth\AuthenticatableInterface;
use Semitexa\Core\Auth\AuthResult;
use Semitexa\Core\Discovery\DiscoveredRoute;
use Semitexa\Core\Exception\AccessDeniedException;
use Semitexa\Core\Http\PayloadHydrator;
use Semitexa\Core\Lifecycle\CurrentRequestStore;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Core\Pipeline\RequestPipelineContext;
use Semitexa\Core\Exception\ServiceUnavailableException;
use Semitexa\Core\Request;
use Semitexa\Core\Session\SessionInterface;
use Semitexa\Core\Tenant\DefaultTenantContext;
use Semitexa\Core\Tenant\Layer\OrganizationValue;
use Semitexa\Core\Tenant\TenantContextInterface;
use Semitexa\Core\Tenant\TenantContextStoreInterface;
use Semitexa\Orm\Application\Service\Uuid7;
use Semitexa\Orm\Domain\Model\ConnectionConfig;
use Semitexa\Orm\OrmManager;
use Semitexa\Os\Application\Handler\PayloadHandler\ActEnterHandler;
use Semitexa\Os\Application\Handler\PayloadHandler\ActLeaveHandler;
use Semitexa\Os\Application\Handler\PayloadHandler\ActStartHandler;
use Semitexa\Os\Application\Handler\PayloadHandler\AgentEndHandler;
use Semitexa\Os\Application\Handler\PayloadHandler\OsLoginHandler;
use Semitexa\Os\Application\Handler\PayloadHandler\OsLogoutHandler;
use Semitexa\Os\Application\Handler\PayloadHandler\PasswordChangeHandler;
use Semitexa\Os\Application\Handler\PayloadHandler\SessionEndHandler;
use Semitexa\Os\Application\Handler\PayloadHandler\TokenIssueHandler;
use Semitexa\Os\Application\Handler\PayloadHandler\TokenRevokeHandler;
use Semitexa\Os\Application\Payload\Request\ActEnterPayload;
use Semitexa\Os\Application\Payload\Request\ActLeavePayload;
use Semitexa\Os\Application\Payload\Request\ActStartPayload;
use Semitexa\Os\Application\Payload\Request\AgentEndPayload;
use Semitexa\Os\Application\Payload\Request\NotesSavePayload;
use Semitexa\Os\Application\Payload\Request\OsLoginPayload;
use Semitexa\Os\Application\Payload\Request\OsLogoutPayload;
use Semitexa\Os\Application\Payload\Request\PasswordChangePayload;
use Semitexa\Os\Application\Payload\Request\ProviderConnectionActPayload;
use Semitexa\Os\Application\Payload\Request\ProviderConnectionSavePayload;
use Semitexa\Os\Application\Payload\Request\ProviderModelsPayload;
use Semitexa\Os\Application\Payload\Request\ProvidersAppPayload;
use Semitexa\Os\Application\Payload\Request\SessionEndPayload;
use Semitexa\Os\Application\Payload\Request\TokenIssuePayload;
use Semitexa\Os\Application\Payload\Request\TokenRevokePayload;
use Semitexa\Os\Application\Payload\Session\OsAgentRequestSegment;
use Semitexa\Os\Application\Resource\Response\OsLoginResource;
use Semitexa\Os\Application\Service\ModelConnectionRequests;
use Semitexa\Os\Application\Service\OsActAccess;
use Semitexa\Os\Application\Service\OsActBanner;
use Semitexa\Os\Application\Service\OsActReturn;
use Semitexa\Os\Application\Service\OsAdminSession;
use Semitexa\Os\Application\Service\OsAuthPolicy;
use Semitexa\Os\Application\Service\OsPersonalTokens;
use Semitexa\Os\Application\Service\OsPreferences;
use Semitexa\Os\Application\Service\OsSiteAddress;
use Semitexa\Os\Application\Service\OsSkillScope;
use Semitexa\Os\Domain\Exception\TokenRefusedException;
use Semitexa\Os\Pipeline\OsActRecord;
use Semitexa\Os\Pipeline\OsAdminGate;
use Semitexa\Platform\Settings\Domain\Contract\SettingsStoreInterface;
use Semitexa\Platform\User\Application\Service\ActingAsUser;
use Semitexa\Platform\User\Application\Service\SecurityJournal;
use Semitexa\Platform\User\Application\Service\SignInRegistry;
use Semitexa\Platform\User\Domain\Contract\PlatformUserRepositoryInterface;
use Semitexa\Platform\User\Domain\Enum\UserRole;
use Semitexa\Platform\User\Domain\Exception\ActRefusedException;
use Semitexa\Platform\User\Domain\Model\PlatformUser;
use Semitexa\Testing\Traits\BuildsContainerManagedObjects;

/** An owner signs in as a user from the Users app, on the user's own site (tk-os-super-admin-signs-in-as-user). */
final class OsActingTest extends TestCase
{
    use BuildsContainerManagedObjects;

    private const string OWNER = '01900000-0000-7000-8000-000000000001';
    private const string ANNA = '01900000-0000-7000-8000-000000000002';

    private OrmManager $orm;
    private ActingAsUser $acts;
    private OsAdminSession $admins;
    private OsAuthPolicy $policy;
    private MachineCredentialRepository $tokens;
    private ActSite $site;
    private ActConsoleUsers $users;
    private ?AuthenticatableInterface $userBefore;
    private ?AuthResult $resultBefore;
    private ?Request $requestBefore;

    /** @var array<string, string|false> */
    private array $addressesBefore = [];

    protected function setUp(): void
    {
        $this->userBefore = AuthContextStore::getUser();
        $this->resultBefore = AuthContextStore::getResult();
        $this->requestBefore = CurrentRequestStore::get();
        AuthContextStore::clear();
        CurrentRequestStore::clear();
        foreach (['TENANT_CLOUD_DOMAIN', 'TENANT_CLINIC_DOMAIN'] as $name) {
            $this->addressesBefore[$name] = getenv($name);
            putenv($name);
        }
        $this->orm = new OrmManager(config: new ConnectionConfig(driver: 'sqlite', sqliteMemory: true));
        foreach ([
            'CREATE TABLE platform_user_sign_in (handle_hash CHAR(64) PRIMARY KEY, id CHAR(32) NOT NULL, user_id VARCHAR(36) NOT NULL, tenant_id VARCHAR(64) NOT NULL,
                credential_version INT NOT NULL, started_at DATETIME NOT NULL, last_seen_at DATETIME NOT NULL, client VARCHAR(64) NOT NULL, ended_at DATETIME NULL, ended_reason VARCHAR(32) NULL)',
            'CREATE TABLE platform_user_security_event (id CHAR(32) PRIMARY KEY, user_id VARCHAR(36) NOT NULL, tenant_id VARCHAR(64) NOT NULL,
                kind VARCHAR(32) NOT NULL, at DATETIME NOT NULL, client VARCHAR(64) NOT NULL, detail VARCHAR(1024) NOT NULL)',
            'CREATE TABLE platform_user_act (id CHAR(32) PRIMARY KEY, secret_hash CHAR(64) NOT NULL UNIQUE, actor_id VARCHAR(36) NOT NULL, actor_sign_in CHAR(64) NOT NULL,
                actor_credential_version INT NOT NULL, target_id VARCHAR(36) NOT NULL, tenant_id VARCHAR(64) NOT NULL, reason VARCHAR(500) NOT NULL, started_at DATETIME NOT NULL,
                ends_at DATETIME NOT NULL, accepted_at DATETIME NULL, ended_at DATETIME NULL, ended_reason VARCHAR(32) NULL)',
            'CREATE TABLE platform_user_act_event (id VARCHAR(36) PRIMARY KEY, act_id CHAR(32) NOT NULL, action VARCHAR(255) NOT NULL, occurred_at DATETIME NOT NULL, seq BIGINT NOT NULL)',
            'CREATE TABLE platform_user (id BLOB PRIMARY KEY, tenant_id VARCHAR(64) NOT NULL, status VARCHAR(16) NOT NULL DEFAULT "active",
                role VARCHAR(32) NOT NULL, credential_version INT NOT NULL DEFAULT 0)',
            'CREATE TABLE api_machine_credentials (id BLOB PRIMARY KEY, client_name VARCHAR(255) NOT NULL, secret_hash TEXT NOT NULL, scopes_json TEXT NOT NULL,
                tenant_id VARCHAR(64) NULL, created_at DATETIME NOT NULL, last_used_at DATETIME NULL, request_count INT NOT NULL DEFAULT 0, rotated_at DATETIME NULL,
                revoked_at DATETIME NULL, expires_at DATETIME NULL, owner_user_id VARCHAR(64) NULL, first_used_at DATETIME NULL)',
        ] as $sql) {
            $this->orm->getAdapter()->execute($sql);
        }
        foreach ([self::OWNER => '', self::ANNA => 'clinic'] as $id => $home) {
            $this->orm->getAdapter()->execute('INSERT INTO platform_user (id, tenant_id, role) VALUES (:id, :site, :role)', ['id' => Uuid7::toBytes($id), 'site' => $home, 'role' => $id === self::OWNER ? 'owner' : 'admin']);
        }
        // Anna's password is still the one the operator issued, as every new client's is.
        $this->users = new ActConsoleUsers([
            self::OWNER => new PlatformUser(id: self::OWNER, email: 'boss@cloud.test', passwordHash: 'x', displayName: 'Boss', role: UserRole::Owner),
            self::ANNA => new PlatformUser(id: self::ANNA, email: 'anna@clinic.test', passwordHash: 'x', displayName: 'Anna <b>', tenantId: 'clinic', role: UserRole::Admin, passwordIssuedByOperator: true),
        ]);
        $this->site = new ActSite();
        $journal = $this->createWithDependencies(SecurityJournal::class, ['orm' => $this->orm]);
        $signIns = $this->createWithDependencies(SignInRegistry::class, ['orm' => $this->orm]);
        $this->acts = $this->createWithDependencies(ActingAsUser::class, ['orm' => $this->orm, 'users' => $this->users, 'journal' => $journal, 'signIns' => $signIns]);
        $this->admins = $this->createWithDependencies(OsAdminSession::class, [
            'users' => $this->users, 'signIns' => $signIns, 'acts' => $this->acts, 'tenants' => $this->site,
            'preferences' => $this->createWithDependencies(OsPreferences::class, ['settings' => $this->createStub(SettingsStoreInterface::class)]),
        ]);
        $this->policy = new OsAuthPolicy();
        $this->tokens = $this->createWithDependencies(MachineCredentialRepository::class, ['orm' => $this->orm]);
    }

    protected function tearDown(): void
    {
        $this->orm->shutdown();
        AuthContextStore::clear();
        if ($this->userBefore !== null) {
            AuthContextStore::setUser($this->userBefore);
        }
        if ($this->resultBefore !== null) {
            AuthContextStore::setResult($this->resultBefore);
        }
        CurrentRequestStore::clear();
        if ($this->requestBefore !== null) {
            CurrentRequestStore::set($this->requestBefore);
        }
        foreach ($this->addressesBefore as $name => $value) {
            putenv($value === false ? $name : $name . '=' . $value);
        }
    }

    #[Test]
    public function the_card_s_form_sends_the_owner_to_the_user_s_site_where_they_are_the_user(): void
    {
        $own = $this->owner();
        $there = new ActSession();

        self::assertSame('/os', $this->follow($there, $this->link($own)));

        self::assertSame(self::ANNA, $this->admins->currentHere($there)?->getId());
        self::assertSame('Fix the gallery', $this->admins->principalHere($there)?->act?->reason);
        self::assertSame(1, $there->rotations, 'the id anyone could have planted is not the one that acts');
        $this->site->id = 'cloud';
        self::assertSame(self::OWNER, $this->admins->currentHere($own)?->getId(), 'the owner\'s own console is untouched');
    }

    #[Test]
    public function a_link_works_once_and_on_its_site_only(): void
    {
        $link = $this->link($this->owner());
        $session = new ActSession();
        $this->site->id = 'shop';
        self::assertNull($this->follow($session, $link));
        self::assertNull($this->admins->current($session));
        $this->site->id = 'clinic';
        self::assertSame('/os', $this->follow($session, $link));
        self::assertNull($this->follow(new ActSession(), $link), 'used');

        $nobody = new ActSession();
        self::assertSame('/os', $this->follow($nobody, ''), 'no link: the console, which asks to sign in');
        self::assertNull($this->admins->current($nobody));
    }

    #[Test]
    public function only_an_owner_starts_and_not_without_a_reason(): void
    {
        self::assertTrue(OsAdminGate::roleOpens(UserRole::Owner, ActStartPayload::class));
        self::assertFalse(OsAdminGate::roleOpens(UserRole::Admin, ActStartPayload::class));

        $answer = $this->start($this->owner(), self::ANNA, '');
        self::assertSame(422, $answer->getStatusCode());
        self::assertSame(['error' => 'Say why you sign in as this user.'], self::said($answer), 'said in the card, no page of its own');
        self::assertSame(['error' => 'There is no such user.'], self::said($this->start($this->owner(), 'nobody', 'x')));
        self::assertSame(['error' => 'Nobody signs in as an owner.'], self::said($this->start($this->owner(), self::OWNER, 'x')));
    }

    #[Test]
    public function the_link_leads_to_the_user_s_site_or_nowhere_when_its_address_is_not_known(): void
    {
        $owner = $this->owner();
        self::assertStringStartsWith('/os/act?link=', self::said($this->start($owner, self::ANNA, 'x'))['url'] ?? '', 'this very site');

        $this->site->id = 'cloud';
        $unknown = $this->start($owner, self::ANNA, 'x');
        self::assertSame(422, $unknown->getStatusCode());
        self::assertSame(['error'], array_keys(self::said($unknown)));

        putenv('TENANT_CLINIC_DOMAIN=clinic.example.test');
        try {
            self::assertStringContainsString('no way back', self::said($this->start($owner, self::ANNA, 'x'))['error'] ?? '', 'the console\'s own address is not known');
            putenv('TENANT_CLOUD_DOMAIN=cloud.example.test');
            $url = self::said($this->start($owner, self::ANNA, 'x'))['url'] ?? '';
        } finally {
            putenv('TENANT_CLOUD_DOMAIN');
            putenv('TENANT_CLINIC_DOMAIN');
        }
        self::assertMatchesRegularExpression('#^https?://clinic\.example\.test/os/act\?link=[\w-]{43}&from=cloud$#', $url);
    }

    #[Test]
    public function leaving_is_back_in_the_owner_s_own_session_where_there_is_one(): void
    {
        // One browser session for both: the owner works on the site's own host.
        $session = $this->owner();
        $this->follow($session, $this->link($session));
        self::assertSame(self::ANNA, $this->admins->currentHere($session)?->getId());

        $asked = new OsAgentRequestSegment();
        $asked->setQuery('{}');
        $session->setPayload($asked);

        self::assertSame('/os', $this->leave($session)->getRedirectUrl());
        self::assertSame('', $session->getPayload(OsAgentRequestSegment::class)->getQuery(), 'an application that asked the user does not ask the owner');
        self::assertSame(self::OWNER, $this->admins->currentHere($session)?->getId());
        self::assertSame(ActingAsUser::ENDED_BY_ACTOR, $this->acts->acts()[0]->endedReason);

        // Another host has another session: back is to the console they came from, one step all the same.
        putenv('TENANT_CLOUD_DOMAIN=cloud.example.test');
        try {
            foreach (['cloud' => '#^https?://cloud\.example\.test/os$#', 'evil.example' => '#^/os$#'] as $from => $back) {
                $there = new ActSession();
                $this->follow($there, $this->link($session), $from);
                $answer = $this->leave($there);
                self::assertSame(303, $answer->getStatusCode());
                self::assertMatchesRegularExpression($back, (string) $answer->getRedirectUrl());
                self::assertNull($this->admins->current($there));
            }
        } finally {
            putenv('TENANT_CLOUD_DOMAIN');
        }
    }

    /** Anna's own sign-in was here before: the owner was led to her desktop instead of their console. */
    #[Test]
    public function leaving_leads_to_the_console_they_came_from_whoever_is_signed_in_beneath(): void
    {
        $there = new ActSession();
        $this->admins->signIn($there, $this->users->findById(self::ANNA) ?? self::fail(), 'Firefox on Linux');
        putenv('TENANT_CLOUD_DOMAIN=cloud.example.test');
        $this->follow($there, $this->link($this->owner()), 'cloud');

        self::assertMatchesRegularExpression('#^https?://cloud\.example\.test/os$#', (string) $this->leave($there)->getRedirectUrl());
        self::assertSame(self::ANNA, $this->admins->currentHere($there)?->getId());
        self::assertNull($this->admins->currentPrincipal($there)?->act);
    }

    /** The handle was dropped and "left" was said, while the act went on with nobody able to end it. */
    #[Test]
    public function an_act_that_cannot_be_read_is_not_left_until_it_can_be(): void
    {
        $there = new ActSession();
        $this->follow($there, $this->link($this->owner()));
        $rename = fn (string $from, string $to) => $this->orm->getAdapter()->execute("ALTER TABLE {$from} RENAME TO {$to}");
        $rename('platform_user_act', 'platform_user_act_away');
        try {
            $this->leave($there);
            self::fail('said to be left');
        } catch (ServiceUnavailableException $e) {
            self::assertSame(503, $e->getStatusCode()->value);
        } finally {
            $rename('platform_user_act_away', 'platform_user_act');
        }

        self::assertSame(self::ANNA, $this->admins->currentHere($there)?->getId(), 'still acting');
        $this->leave($there);
        self::assertSame(ActingAsUser::ENDED_BY_ACTOR, $this->acts->acts()[0]->endedReason);
    }

    /** The link was spent first, and the browser then had neither the old act nor the new one. */
    #[Test]
    public function a_link_is_not_spent_while_the_act_held_here_cannot_be_read(): void
    {
        $there = new ActSession();
        $this->follow($there, $this->link($this->owner()));
        $link = $this->link($this->owner());
        $this->users->unreadable = 1;
        try {
            $this->follow($there, $link);
            self::fail('followed');
        } catch (ServiceUnavailableException $e) {
            self::assertSame(503, $e->getStatusCode()->value);
        }

        self::assertSame('/os', $this->follow($there, $link), 'the same link, a moment later');
        self::assertCount(2, $this->acts->acts());
        self::assertCount(1, array_filter($this->acts->acts(), static fn ($a): bool => $a->endedReason === ActingAsUser::ENDED_BY_ACTOR), 'the act before it is ended');
    }

    /** An open desktop goes on asking after the act is over: the second poll used to be the owner's, and so was what was typed next. */
    #[Test]
    public function an_act_that_is_over_leaves_nobody_until_a_page_is_opened(): void
    {
        $session = $this->owner();
        $this->follow($session, $this->link($session));
        self::assertNull($this->return()->afterOver($session), 'not while it goes on');
        $this->acts->endAllAs(self::ANNA, ActingAsUser::ENDED_DISABLED, new \DateTimeImmutable());

        foreach (['a poll', 'the next poll', 'a note saved'] as $request) {
            self::assertNull($this->admins->currentHere($session), $request . ' is not turned into the owner\'s');
        }

        $page = $this->handler(OsLoginHandler::class, $session, ['policy' => $this->policy, 'return' => $this->return()])->handle(new OsLoginPayload(), new OsLoginResource());
        self::assertSame('/os', $page->getRedirectUrl());
        self::assertSame(self::OWNER, $this->admins->currentHere($session)?->getId());
        self::assertNull($this->return()->afterOver($session), 'once');
    }

    /** On a host of the user's own the owner has no session: they were left before the user's sign-in form. */
    #[Test]
    public function after_an_act_on_another_host_the_owner_is_led_back_to_the_console_they_came_from(): void
    {
        putenv('TENANT_CLOUD_DOMAIN=cloud.example.test');
        try {
            $over = new ActSession();
            $this->follow($over, $this->link($this->owner()), 'cloud');
            $this->acts->endAllAs(self::ANNA, ActingAsUser::ENDED_DISABLED, new \DateTimeImmutable());
            $signedOut = new ActSession();
            $this->follow($signedOut, $this->link($this->owner()), 'cloud');

            $open = $this->handler(OsLoginHandler::class, $over, ['policy' => $this->policy, 'return' => $this->return()])->handle(new OsLoginPayload(), new OsLoginResource());
            $out = $this->handler(OsLogoutHandler::class, $signedOut, ['policy' => $this->policy, 'return' => $this->return()])->handle(new OsLogoutPayload(), new OsLoginResource());
            foreach (['the act ran out' => $open, 'signed out while acting' => $out] as $what => $answer) {
                self::assertMatchesRegularExpression('#^https?://cloud\.example\.test/os$#', (string) $answer->getRedirectUrl(), $what);
            }
        } finally {
            putenv('TENANT_CLOUD_DOMAIN');
        }
        self::assertEqualsCanonicalizing([ActingAsUser::ENDED_DISABLED, ActingAsUser::ENDED_BY_ACTOR], array_map(static fn ($a) => $a->endedReason, $this->acts->acts()));
        $nobody = $this->handler(OsLogoutHandler::class, new ActSession(), ['policy' => $this->policy, 'return' => $this->return()])->handle(new OsLogoutPayload(), new OsLoginResource());
        self::assertSame('/os/login', $nobody->getRedirectUrl());
    }

    /** "Back to my console" led to http://localhost from an install that names no address of its own. */
    #[Test]
    public function nobody_is_sent_to_another_site_from_a_console_with_no_known_address(): void
    {
        $owner = $this->owner();
        $this->site->id = '';
        $before = [];
        foreach (['APP_URL', 'ROBOTS_HOST', 'APP_HOST'] as $name) {
            $before[$name] = getenv($name);
            putenv($name . '=');
        }
        putenv('TENANT_CLINIC_DOMAIN=clinic.example.test');
        try {
            putenv('APP_HOST=www.example.test');
            $refused = $this->start($owner, self::ANNA, 'x');
            putenv('APP_URL=https://console.example.test');
            $started = $this->start($owner, self::ANNA, 'x');
        } finally {
            putenv('TENANT_CLINIC_DOMAIN');
            foreach ($before as $name => $value) {
                putenv($value === false ? $name : $name . '=' . $value);
            }
        }
        self::assertSame(422, $refused->getStatusCode());
        self::assertStringContainsString('Set APP_URL.', self::said($refused)['error'] ?? '');
        self::assertSame(201, $started->getStatusCode());
        self::assertSame([], $this->acts->acts(), 'neither was followed');
    }

    /** The user's password is reset while the owner's page makes a token for an agent: nobody gets it, and its act is over. */
    #[Test]
    public function an_agent_s_token_made_while_the_user_s_password_is_reset_ends_with_its_act(): void
    {
        $there = new ActSession();
        $this->follow($there, $this->link($this->owner()));
        $issuer = $this->createWithDependencies(MachineCredentialIssuer::class, ['credentials' => $this->tokens]);
        $tokens = $this->createWithDependencies(OsPersonalTokens::class, ['issuer' => $issuer, 'store' => $this->tokens, 'acts' => $this->acts, 'users' => $this->users, 'endpointInstalled' => true]);
        $principal = $this->admins->currentPrincipal($there) ?? self::fail();
        $this->users->update($principal->user->withPasswordHash('y'));

        try {
            $tokens->issue($principal->user, 'the agent', $principal->act ?? self::fail());
            self::fail('the user has another password now');
        } catch (TokenRefusedException $e) {
            self::assertStringContainsString('No token was made.', $e->getMessage());
        }

        $made = $this->tokens->findOwnedBy(self::ANNA);
        self::assertSame([true], array_map(static fn (MachineCredential $token): bool => $token->isRevoked(), $made));
        self::assertNull($this->acts->checkId((string) $made[0]->getActId(), new \DateTimeImmutable())->act);
    }

    /** Settings was open while the act ended: why is said in words, not as a failure of the server. */
    #[Test]
    public function an_agent_is_not_connected_by_an_act_that_is_over(): void
    {
        $there = new ActSession();
        $this->follow($there, $this->link($this->owner()));
        $issuer = $this->createWithDependencies(MachineCredentialIssuer::class, ['credentials' => $this->tokens]);
        $tokens = $this->createWithDependencies(OsPersonalTokens::class, ['issuer' => $issuer, 'store' => $this->tokens, 'acts' => $this->acts, 'users' => $this->users, 'endpointInstalled' => true]);
        $principal = $this->admins->currentPrincipal($there) ?? self::fail();
        $act = $principal->act ?? self::fail();
        $this->acts->end($act->id, ActingAsUser::ENDED_REVOKED, new \DateTimeImmutable());

        try {
            $tokens->issue($principal->user, 'the agent', $act);
            self::fail('the act is over');
        } catch (TokenRefusedException $e) {
            self::assertInstanceOf(ActRefusedException::class, $e->getPrevious());
        }
        self::assertSame([], $this->tokens->findOwnedBy(self::ANNA));
    }

    /** The list reads the latest acts: a live token older than all of them had no button and could not be taken back. */
    #[Test]
    public function a_live_token_is_listed_and_revoked_however_many_came_after_it(): void
    {
        $there = new ActSession();
        $this->follow($there, $this->link($this->owner()));
        $issuer = $this->createWithDependencies(MachineCredentialIssuer::class, ['credentials' => $this->tokens]);
        $tokens = $this->createWithDependencies(OsPersonalTokens::class, ['issuer' => $issuer, 'store' => $this->tokens, 'acts' => $this->acts, 'endpointInstalled' => true]);
        $anna = $this->users->findById(self::ANNA) ?? self::fail();
        $first = $tokens->issue($anna, 'the first', $this->admins->currentPrincipal($there)->act ?? self::fail(), 90)->credential;
        for ($i = 0; $i < 101; $i++) {
            $this->orm->getAdapter()->execute(
                "INSERT INTO platform_user_act SELECT :id, :hash, actor_id, '', actor_credential_version, target_id, tenant_id, reason, '2099-01-01 00:00:00', '2099-02-01 00:00:00', '2099-01-01 00:00:00', '2099-01-02 00:00:00', 'revoked' FROM platform_user_act WHERE id = :from",
                ['id' => 'later' . $i, 'hash' => 'h' . $i, 'from' => $first->getActId()],
            );
        }

        self::assertSame(['the first'], array_map(static fn (array $a): string => $a['token']->getClientName(), $tokens->agents($anna)));
        $this->acts->end((string) $first->getActId(), ActingAsUser::ENDED_REVOKED, new \DateTimeImmutable());
        self::assertTrue($tokens->revokeAgent($anna, $first->getId()), 'also when its act was ended and the token was not');
        self::assertTrue($this->tokens->findOwnedBy(self::ANNA)[0]->isRevoked());
        self::assertNull($this->acts->checkId((string) $first->getActId(), new \DateTimeImmutable())->act);
    }

    #[Test]
    public function on_another_site_of_a_shared_cookie_the_owner_is_still_themselves(): void
    {
        $session = $this->owner();
        $this->follow($session, $this->link($session));
        $this->site->id = 'cloud';

        self::assertSame(self::OWNER, $this->admins->currentHere($session)?->getId());
        self::assertNull($this->admins->currentPrincipal($session)?->act);
    }

    #[Test]
    public function signing_out_or_in_ends_the_act_and_signing_out_only_that(): void
    {
        $session = $this->owner();
        $this->follow($session, $this->link($session));
        $this->admins->signOut($session);
        self::assertSame(self::OWNER, $this->admins->current($session)?->getId());

        $this->follow($session, $this->link($session));
        $this->admins->signIn($session, $this->users->findById(self::OWNER) ?? self::fail(), 'Firefox on Linux');
        self::assertNull($this->admins->currentPrincipal($session)?->act);
        self::assertSame([ActingAsUser::ENDED_BY_ACTOR, ActingAsUser::ENDED_BY_ACTOR], array_map(static fn ($a) => $a->endedReason, $this->acts->acts()));
    }

    #[Test]
    public function what_belongs_to_the_account_alone_is_refused_and_an_issued_password_stops_nobody(): void
    {
        $there = new ActSession();
        $this->follow($there, $this->link($this->owner()));

        $password = $this->handler(PasswordChangeHandler::class, $there, ['users' => $this->users])->handle(new PasswordChangePayload(), new ResourceResponse());
        $sessions = $this->handler(SessionEndHandler::class, $there, [])->handle(new SessionEndPayload(), new ResourceResponse());
        $end = new AgentEndPayload();
        $end->setId('0193e9a0-0000-7000-8000-000000000001');
        $agent = $this->handler(AgentEndHandler::class, $there, [])->handle($end, new ResourceResponse());
        self::assertSame([403, 403, 403], [$password->getStatusCode(), $sessions->getStatusCode(), $agent->getStatusCode()]);
        self::assertStringContainsString('leave their account first', (string) $password->getContent());

        $gate = $this->createWithDependencies(OsAdminGate::class, ['policy' => $this->policy, 'tenants' => $this->site]);
        $acting = $this->context(new NotesSavePayload(), 'POST', '/os/notes', $there);
        $gate->handle($acting);
        $acting->authResult = AuthResult::successAsUser(new \Semitexa\Platform\User\Auth\UserPrincipal($this->users->findById(self::ANNA) ?? self::fail()));
        $this->expectExceptionMessage('Replace the password your operator issued');
        $gate->handle($acting);
    }

    /** A provider is sent the platform's key on the word of such a request. */
    #[Test]
    public function the_connections_to_model_providers_are_the_owner_s_and_out_of_reach_while_acting(): void
    {
        $here = $this->owner();
        $there = new ActSession();
        $this->follow($there, $this->link($here));
        $requests = $this->createWithDependencies(ModelConnectionRequests::class, ['scope' => $this->createWithDependencies(OsSkillScope::class, ['policy' => $this->policy, 'admins' => $this->admins])]);
        $gate = $this->createWithDependencies(OsAdminGate::class, ['policy' => $this->policy, 'tenants' => $this->site]);

        self::assertSame([true, false, false], array_map($requests->mayBeMadeBy(...), [$here, $there, new ActSession()]));
        $refused = [];
        foreach ([new ProvidersAppPayload(), new ProviderConnectionSavePayload(), new ProviderConnectionActPayload(), new ProviderModelsPayload()] as $payload) {
            $gate->handle($this->context($payload, 'POST', '/os/app/providers', $here));
            try {
                $gate->handle($this->context($payload, 'POST', '/os/app/providers', $there));
            } catch (AccessDeniedException $e) {
                $refused[] = $e->getMessage();
            }
        }
        self::assertSame(array_fill(0, 4, 'Only an owner of this install opens this.'), $refused);
    }

    #[Test]
    public function a_token_made_while_acting_is_the_act_s_and_no_token_of_the_user(): void
    {
        $there = new ActSession();
        $this->follow($there, $this->link($this->owner()));
        $issuer = $this->createWithDependencies(MachineCredentialIssuer::class, ['credentials' => $this->tokens]);
        $tokens = $this->createWithDependencies(OsPersonalTokens::class, ['issuer' => $issuer, 'store' => $this->tokens, 'acts' => $this->acts, 'endpointInstalled' => true]);
        $anna = $this->users->findById(self::ANNA) ?? self::fail();
        $act = $this->admins->currentPrincipal($there)->act ?? self::fail();
        $hers = $tokens->issue($anna, 'her laptop')->credential;

        $payload = new TokenIssuePayload();
        $payload->setName('support agent');
        self::assertSame(201, $this->handler(TokenIssueHandler::class, $there, ['tokens' => $tokens])->handle($payload, new ResourceResponse())->getStatusCode());

        self::assertEqualsCanonicalizing(['her laptop'], array_map(static fn ($c) => $c->getClientName(), $tokens->of($anna)));
        $made = $tokens->of($anna, $act);
        self::assertSame(['support agent'], array_map(static fn ($c) => $c->getClientName(), $made));
        $agent = $tokens->agents($anna)[0]['act'];
        self::assertSame([$agent->id, true], [$made[0]->getActId(), $agent->id !== $act->id], 'an act of its own');
        self::assertSame([$agent->endsAt->getTimestamp(), 7], [$made[0]->getExpiresAt()?->getTimestamp(), $agent->startedAt->diff($agent->endsAt)->days]);
        self::assertNull($hers->getExpiresAt(), 'her own has no end unless one is asked for');
        self::assertSame(90, (int) round((($tokens->issue($anna, 'her phone', null, 90)->credential->getExpiresAt()?->getTimestamp() ?? 0) - time()) / 86400));
        $payload->setDays(31);
        self::assertSame(422, $this->handler(TokenIssueHandler::class, $there, ['tokens' => $tokens])->handle($payload, new ResourceResponse())->getStatusCode());

        $revoke = function (string $id) use ($there, $tokens): int {
            $payload = new TokenRevokePayload();
            $payload->setId($id);

            return $this->handler(TokenRevokeHandler::class, $there, ['tokens' => $tokens])->handle($payload, new ResourceResponse())->getStatusCode();
        };
        $access = $this->createWithDependencies(OsActAccess::class, ['acts' => $this->acts]);
        $now = new \DateTimeImmutable();
        $this->leave($there);
        CurrentRequestStore::set(new Request('POST', '/mcp', ['Content-Type' => 'application/json'], [], [], [], [], '{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"cms_page_update","arguments":{"title":"secret"}}}'));
        try {
            self::assertTrue($access->admit($agent->id, self::ANNA, 'clinic', 'POST /mcp', $now), 'the agent goes on without the owner');
        } finally {
            CurrentRequestStore::clear();
        }
        self::assertFalse($access->admit($agent->id, self::OWNER, 'clinic', 'POST /mcp', $now));
        self::assertFalse($access->admit($agent->id, self::ANNA, 'shop', 'POST /mcp', $now));
        self::assertSame(['POST /mcp tools/call cms_page_update'], array_column($this->acts->done($agent->id), 'action'));

        $this->follow($there, $this->link($this->owner()));
        self::assertSame([404, 200], [$revoke($hers->getId()), $revoke($made[0]->getId())]);
        self::assertFalse($access->admit($agent->id, self::ANNA, 'clinic', 'POST /mcp', $now));
        self::assertTrue($tokens->of($anna, $act)[0]->isRevoked());
        self::assertFalse($tokens->revokeAgent($anna, $hers->getId()), 'the card takes back no token of the user\'s own');
    }

    #[Test]
    public function every_change_is_recorded_before_it_is_made_and_refused_when_it_cannot_be(): void
    {
        $there = new ActSession();
        $this->follow($there, $this->link($this->owner()));
        $act = $this->admins->currentPrincipal($there)->act ?? self::fail();
        $record = $this->createWithDependencies(OsActRecord::class, ['acts' => $this->acts]);

        $record->handle($this->context(new NotesSavePayload(), 'GET', '/os/app/notes', $there));
        $record->handle($this->context(new ActLeavePayload(), 'POST', '/os/act/leave', $there));
        $rerun = $this->context(new NotesSavePayload(), 'POST', '/os/notes', $there);
        $rerun->reRun = true;
        $record->handle($rerun);
        $record->handle($this->context(new NotesSavePayload(), 'POST', '/os/notes', $this->owner()));
        self::assertSame([], $this->acts->done($act->id));

        $record->handle($this->context(new NotesSavePayload(), 'POST', '/os/notes', $there));
        $record->handle($this->context(new NotesSavePayload(), 'DELETE', '/blog/7', $there));
        self::assertSame(['POST /os/notes', 'DELETE /blog/7'], array_column($this->acts->done($act->id), 'action'));

        $context = $this->context(new NotesSavePayload(), 'POST', '/os/notes', $there);
        $this->orm->getAdapter()->execute('DROP TABLE platform_user_act_event');
        $this->expectException(AccessDeniedException::class);
        $record->handle($context);
    }

    #[Test]
    public function a_late_link_is_said_in_a_dialog_of_the_desktop_it_came_from(): void
    {
        putenv('TENANT_CLOUD_DOMAIN=cloud.example.test');
        try {
            $payload = new ActEnterPayload();
            $payload->setLink('spent');
            $payload->setFrom('cloud');
            $answer = $this->handler(ActEnterHandler::class, new ActSession(), ['policy' => $this->policy, 'acts' => $this->acts, 'sites' => $this->sites()])->handle($payload, new ResourceResponse());
        } finally {
            putenv('TENANT_CLOUD_DOMAIN');
        }
        self::assertMatchesRegularExpression('#^https?://cloud\.example\.test/os\?act=late$#', (string) $answer->getRedirectUrl());

        $banner = $this->createWithDependencies(OsActBanner::class, ['policy' => $this->policy]);
        $said = static function (string $path, string $act = '') use ($banner): string {
            CurrentRequestStore::set(new Request('GET', $path, [], $act === '' ? [] : ['act' => $act], [], [], []));
            try {
                return $banner->bodyEnd();
            } finally {
                CurrentRequestStore::clear();
            }
        };
        self::assertStringContainsString('<dialog data-act-late', $said('/os', 'late'));
        self::assertSame(['', ''], [$said('/os'), $said('/blog', 'late')]);
    }

    #[Test]
    public function every_page_says_so_with_the_way_back(): void
    {
        $there = new ActSession();
        $this->follow($there, $this->link($this->owner()));
        $banner = $this->createWithDependencies(OsActBanner::class, ['policy' => $this->policy]);
        self::assertSame('', $banner->bodyEnd(), 'a guest');

        $principal = $this->admins->currentPrincipal($there) ?? self::fail();
        AuthContextStore::setUser($principal);
        $html = $banner->bodyEnd();
        self::assertStringContainsString('Signed in as Anna &lt;b&gt; until ' . $principal->act?->endsAt->setTimezone(new \DateTimeZone('UTC'))->format('H:i') . ' UTC', $html);
        self::assertStringContainsString('<form method="post" action="/os/act/leave"', $html);

        AuthContextStore::setUser(new \Semitexa\Platform\User\Auth\UserPrincipal($principal->user));
        self::assertSame('', $banner->bodyEnd(), 'the user themselves');
    }

    private function owner(): ActSession
    {
        $session = new ActSession();
        $this->admins->signIn($session, $this->users->findById(self::OWNER) ?? self::fail(), 'Firefox on Linux');
        $session->rotations = 0;

        return $session;
    }

    private function start(ActSession $session, string $user, string $reason): ResourceResponse
    {
        $payload = new ActStartPayload();
        $payload->setUserId($user);
        $payload->setReason($reason);

        return $this->handler(ActStartHandler::class, $session, ['users' => $this->users, 'acts' => $this->acts, 'sites' => $this->sites()])->handle($payload, new ResourceResponse());
    }

    /** @return array<string, string> */
    private static function said(ResourceResponse $answer): array
    {
        $said = json_decode($answer->getContent(), true, 8, JSON_THROW_ON_ERROR);

        $texts = [];
        foreach (is_array($said) ? $said : [] as $key => $value) {
            if (is_string($value)) {
                $texts[(string) $key] = $value;
            }
        }

        return $texts;
    }

    private function sites(): OsSiteAddress
    {
        return $this->createWithDependencies(OsSiteAddress::class, ['tenants' => $this->site]);
    }

    private function return(): OsActReturn
    {
        return $this->createWithDependencies(OsActReturn::class, ['admins' => $this->admins, 'policy' => $this->policy, 'sites' => $this->sites()]);
    }

    private function link(ActSession $session): string
    {
        $url = self::said($this->start($session, self::ANNA, 'Fix the gallery'))['url'] ?? '';
        self::assertStringContainsString(ActEnterPayload::PATH . '?link=', $url);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        self::assertIsString($query['link'] ?? null);

        return $query['link'];
    }

    /** Where the link leads; null when it does not work. */
    private function follow(ActSession $session, string $link, ?string $from = null): ?string
    {
        $from ??= $this->site->id;
        // As the browser asks for it: a setter the address may not fill left every link dead.
        $payload = PayloadHydrator::hydrate(new ActEnterPayload(), new Request('GET', ActEnterPayload::PATH, [], ['link' => $link, 'from' => $from], [], [], []));
        self::assertInstanceOf(ActEnterPayload::class, $payload);
        $answer = $this->handler(ActEnterHandler::class, $session, ['policy' => $this->policy, 'acts' => $this->acts, 'sites' => $this->sites()])->handle($payload, new ResourceResponse());
        self::assertSame(303, $answer->getStatusCode(), 'never a page of its own');

        return str_ends_with((string) $answer->getRedirectUrl(), '/os?act=late') ? null : $answer->getRedirectUrl();
    }

    private function leave(ActSession $session): ResourceResponse
    {
        return $this->createWithDependencies(ActLeaveHandler::class, ['session' => $session, 'policy' => $this->policy, 'return' => $this->return()])->handle(new ActLeavePayload(), new ResourceResponse());
    }

    /**
     * @template T of object
     * @param class-string<T> $class
     * @param array<string, mixed> $with
     * @return T
     */
    private function handler(string $class, ActSession $session, array $with): object
    {
        return $this->createWithDependencies($class, ['session' => $session, 'admins' => $this->admins] + $with);
    }

    private function context(object $payload, string $method, string $path, ActSession $session): RequestPipelineContext
    {
        $context = new RequestPipelineContext($payload, new DiscoveredRoute($path, [$method], null, $payload::class, null, [], 'payload', null, null, null, 'os'), new Request($method, $path, [], [], [], [], []));
        $principal = $this->admins->currentPrincipal($session);
        $context->authResult = $principal === null ? null : AuthResult::successAsUser($principal);

        return $context;
    }
}

final class ActSession implements SessionInterface
{
    public int $rotations = 0;

    /** @var array<class-string, object> */
    private array $segments = [];

    public function getPayload(string $payloadClass): object
    {
        $segment = $this->segments[$payloadClass] ??= new $payloadClass();
        assert($segment instanceof $payloadClass);

        return $segment;
    }

    public function setPayload(object $payload): void { $this->segments[$payload::class] = $payload; }
    public function regenerate(): void { ++$this->rotations; }
    public function get(string $key, mixed $default = null): mixed { return $default; }
    public function set(string $key, mixed $value): void {}
    public function has(string $key): bool { return false; }
    public function remove(string $key): void {}
    public function flash(string $key, mixed $value): void {}
    public function getFlash(string $key, mixed $default = null): mixed { return $default; }
    public function clear(): void { $this->segments = []; }
    public function save(): void {}
    public function getId(): string { return 's'; }
}

final class ActSite implements TenantContextStoreInterface
{
    public string $id = 'clinic';

    public function get(): TenantContextInterface { return $this->tryGet(); }
    public function tryGet(): TenantContextInterface
    {
        $context = new DefaultTenantContext();
        $context->setLayers(new OrganizationValue($this->id));

        return $context;
    }
    public function set(TenantContextInterface $context): void {}
    public function clear(): void {}
}

final class ActConsoleUsers implements PlatformUserRepositoryInterface
{
    /** @param array<string, PlatformUser> $all */
    public function __construct(private array $all) {}

    /** So many reads fail first. */
    public int $unreadable = 0;

    public function findById(string $id): ?PlatformUser
    {
        if ($this->unreadable > 0) {
            --$this->unreadable;

            throw new \RuntimeException('down');
        }

        return $this->all[$id] ?? null;
    }

    public function findByEmail(string $email, ?string $tenantId = null): ?PlatformUser { return null; }
    public function findAll(?string $tenantId = null, bool $includeDisabled = false): array { return array_values($this->all); }
    public function save(PlatformUser $user): void {}
    public function update(PlatformUser $user): void { $this->all[$user->getId()] = $user; }
    public function delete(string $id): void {}
}
