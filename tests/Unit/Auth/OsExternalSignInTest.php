<?php

declare(strict_types=1);

namespace Semitexa\Os\Tests\Unit\Auth;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Auth\Application\Service\ExternalSignIn;
use Semitexa\Auth\Application\Service\ExternalSignInProviders;
use Semitexa\Auth\Domain\Contract\ExternalSignInProviderInterface;
use Semitexa\Auth\Domain\Enum\ExternalSignInRefusal;
use Semitexa\Auth\Domain\Model\ExternalIdentity;
use Semitexa\Auth\Domain\Model\ExternalSignInAttempt;
use Semitexa\Core\Csrf\CsrfToken;
use Semitexa\Core\Event\EventDispatcherInterface;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Core\RateLimit\InMemoryRateLimitStore;
use Semitexa\Core\RateLimit\RateLimiter;
use Semitexa\Core\RateLimit\RateLimitStorage;
use Semitexa\Core\Request;
use Semitexa\Core\Session\Session;
use Semitexa\Core\Session\SessionHandlerInterface;
use Semitexa\Core\Support\DoctorStatus;
use Semitexa\Core\Tenant\Layer\TenantLayerInterface;
use Semitexa\Core\Tenant\Layer\TenantLayerValueInterface;
use Semitexa\Core\Tenant\TenantContextInterface;
use Semitexa\Core\Tenant\TenantContextStoreInterface;
use Semitexa\Locale\Application\Service\Resolver\CookieLocaleResolver;
use Semitexa\Locale\Context\LocaleContextStore;
use Semitexa\Orm\Domain\Model\ConnectionConfig;
use Semitexa\Orm\OrmManager;
use Semitexa\Os\Application\Handler\PayloadHandler\ExternalSignInEndHandler;
use Semitexa\Os\Application\Handler\PayloadHandler\OsConnectHandler;
use Semitexa\Os\Application\Handler\PayloadHandler\OsConnectSubmitHandler;
use Semitexa\Os\Application\Handler\PayloadHandler\OsExternalSignInCallbackHandler;
use Semitexa\Os\Application\Handler\PayloadHandler\OsExternalSignInHandler;
use Semitexa\Os\Application\Handler\PayloadHandler\OsExternalSignInPages;
use Semitexa\Os\Application\Handler\PayloadHandler\OsLoginHandler;
use Semitexa\Os\Application\Handler\PayloadHandler\OsLoginSubmitHandler;
use Semitexa\Os\Application\Payload\Request\ExternalSignInEndPayload;
use Semitexa\Os\Application\Payload\Request\OsConnectPayload;
use Semitexa\Os\Application\Payload\Request\OsConnectSubmitPayload;
use Semitexa\Os\Application\Payload\Request\OsExternalSignInCallbackPayload;
use Semitexa\Os\Application\Payload\Request\OsExternalSignInPayload;
use Semitexa\Os\Application\Payload\Request\OsLoginPayload;
use Semitexa\Os\Application\Payload\Request\OsLoginSubmitPayload;
use Semitexa\Os\Application\Resource\Response\OsConnectResource;
use Semitexa\Os\Application\Resource\Response\OsLoginResource;
use Semitexa\Os\Application\Service\OsAdminSession;
use Semitexa\Os\Application\Service\OsAuthPolicy;
use Semitexa\Os\Application\Service\OsExternalSignIn;
use Semitexa\Os\Application\Service\OsExternalSignInDoctorCheck;
use Semitexa\Os\Application\Service\OsPreferences;
use Semitexa\Os\Application\Service\OsRegistration;
use Semitexa\Os\Application\Service\OsWords;
use Semitexa\Os\Application\Service\SettingsSignInWays;
use Semitexa\Os\Domain\Enum\WindowMode;
use Semitexa\Platform\Settings\Domain\Contract\PersonalSettingClaimsInterface;
use Semitexa\Platform\Settings\Domain\Contract\SettingsStoreInterface;
use Semitexa\Platform\User\Application\Db\MySQL\Repository\PlatformUserRepository;
use Semitexa\Platform\User\Application\Service\EmailVerificationTokenStore;
use Semitexa\Platform\User\Application\Service\ExternalAccounts;
use Semitexa\Platform\User\Application\Service\PasswordHasher;
use Semitexa\Platform\User\Application\Service\SecurityJournal;
use Semitexa\Platform\User\Application\Service\SignInRegistry;
use Semitexa\Platform\User\Application\Service\UserAuthenticator;
use Semitexa\Platform\User\Domain\Contract\SignInConnectedMailerInterface;
use Semitexa\Platform\User\Domain\Enum\UserRole;
use Semitexa\Platform\User\Domain\Enum\UserStatus;
use Semitexa\Platform\User\Domain\Model\PlatformUser;

/**
 * Signing in to the console through an outside provider: real services over an in-memory SQLite, a provider that
 * says whatever a test needs, and one session per browser.
 */
final class OsExternalSignInTest extends TestCase
{
    private const string ANNA = '01900000-0000-7000-8000-000000000001';
    private const string BORIS = '01900000-0000-7000-8000-000000000002';
    private const string PASSWORD = 'correct-horse-battery';
    private const string URL = 'https://clinic.test/os/sign-in/{provider}/callback';

    private OrmManager $orm;
    private PlatformUserRepository $users;
    private ExternalAccounts $accounts;
    private SignInRegistry $signIns;
    private ExternalSignIn $signIn;
    private RateLimitStorage $limits;
    private UserAuthenticator $authenticator;
    private string $url = self::URL;
    private string $host = 'clinic.test';
    private bool $open = true;
    /** @var array<string, string> */
    private array $headers = ['User-Agent' => 'Mozilla/5.0 (X11; Linux x86_64) Firefox/140.0', 'Sec-Fetch-Site' => 'same-origin'];
    private string $path = '/os/sign-in';
    /** @var array<string, string> */
    private array $cookies = [];
    /** @var list<array{string, mixed}> what was kept of a language at a sign-in */
    private array $languages = [];
    /** @var array<string, ExternalIdentity> whom each provider names */
    private array $identities = [];
    /** @var list<string> */
    private array $mails = [];
    /** @var array<string, array<string, mixed>> what the store keeps of each session */
    private array $stored = [];

    protected function setUp(): void
    {
        $this->orm = new OrmManager(config: new ConnectionConfig(driver: 'sqlite', sqliteMemory: true));
        foreach ([
            'CREATE TABLE platform_user (
                id BLOB PRIMARY KEY, email VARCHAR(255) NOT NULL, password_hash TEXT NOT NULL, display_name VARCHAR(255) NOT NULL,
                tenant_id VARCHAR(64) NOT NULL, role VARCHAR(32) NOT NULL, status VARCHAR(16) NOT NULL, created_at DATETIME NOT NULL,
                updated_at DATETIME NULL, last_login_at DATETIME NULL, failed_attempts INT NOT NULL DEFAULT 0, locked_until DATETIME NULL,
                password_issued_by_operator INT NOT NULL DEFAULT 0, credential_version INT NOT NULL DEFAULT 0, row_version INT NOT NULL DEFAULT 0,
                tokens_count_from DATETIME NULL, UNIQUE (tenant_id, email))',
            'CREATE TABLE platform_user_external_sign_in (
                id CHAR(32) PRIMARY KEY, identity_hash CHAR(64) NOT NULL, user_id VARCHAR(36) NOT NULL, tenant_id VARCHAR(64) NOT NULL,
                provider VARCHAR(32) NOT NULL, issuer VARCHAR(255) NOT NULL, name VARCHAR(120) NOT NULL, address VARCHAR(255) NOT NULL,
                connected_at DATETIME NOT NULL, last_used_at DATETIME NULL, UNIQUE (identity_hash, tenant_id))',
            'CREATE TABLE platform_user_email_verification (
                token_hash CHAR(64) PRIMARY KEY, user_id VARCHAR(36) NOT NULL, tenant_id VARCHAR(64) NOT NULL,
                created_at DATETIME NOT NULL, expires_at DATETIME NOT NULL, used_at DATETIME NULL, credential_version INT NOT NULL DEFAULT 0)',
            'CREATE TABLE platform_user_security_event (id CHAR(32) PRIMARY KEY, user_id VARCHAR(36) NOT NULL, tenant_id VARCHAR(64) NOT NULL,
                kind VARCHAR(32) NOT NULL, at DATETIME NOT NULL, client VARCHAR(64) NOT NULL, detail VARCHAR(1024) NOT NULL)',
            'CREATE TABLE platform_user_sign_in (handle_hash CHAR(64) PRIMARY KEY, id CHAR(32) NOT NULL UNIQUE, user_id VARCHAR(36) NOT NULL,
                tenant_id VARCHAR(64) NOT NULL, credential_version INT NOT NULL DEFAULT 0, started_at DATETIME NOT NULL, last_seen_at DATETIME NOT NULL,
                client VARCHAR(64) NOT NULL, ended_at DATETIME NULL, ended_reason VARCHAR(32) NULL)',
        ] as $sql) {
            $this->orm->getAdapter()->execute($sql);
        }
        $this->users = new PlatformUserRepository();
        $this->signIns = new SignInRegistry();
        $journal = new SecurityJournal();
        $links = new EmailVerificationTokenStore();
        $this->accounts = new ExternalAccounts();
        foreach ([$this->users, $this->signIns, $journal, $links, $this->accounts] as $service) {
            self::set($service, 'orm', $this->orm);
        }
        $this->authenticator = new UserAuthenticator();
        self::set($this->authenticator, 'users', $this->users);
        self::set($this->authenticator, 'hasher', new PasswordHasher());

        $providers = new class extends ExternalSignInProviders {
            /** @var list<ExternalSignInProviderInterface> */
            public array $all = [];
            protected function installed(): array { return $this->all; }
        };
        $providers->all = [$this->provider('github', 'GitHub'), $this->provider('gitlab', 'GitLab'), $this->provider('unset', 'Unset', false)];
        $this->signIn = new ExternalSignIn();
        self::set($this->signIn, 'providers', $providers);

        foreach ([
            'users' => $this->users, 'authenticator' => $this->authenticator, 'signUpLinks' => $links, 'journal' => $journal, 'providers' => $providers,
            'events' => new class implements EventDispatcherInterface {
                public function create(string $eventClass, array $payload = []): object { throw new \LogicException('not asked here'); }
                public function dispatch(object $event): void {}
                public function addPostDispatchHook(callable $hook): void {}
            },
            'mailer' => new class (function (string $mail): void { $this->mails[] = $mail; }) implements SignInConnectedMailerInterface {
                public function __construct(private \Closure $sent) {}
                public function sendConnected(PlatformUser $user, string $provider, ExternalIdentity $identity): void { ($this->sent)("{$user->getEmail()} {$provider}"); }
            },
        ] as $property => $service) {
            self::set($this->accounts, $property, $service);
        }
        $this->limits = new RateLimitStorage();
        $this->limits->use(new InMemoryRateLimitStore());

        $this->users->save(self::user(self::ANNA, 'anna@clinic.test'));
        $this->users->save(self::user(self::BORIS, 'boris@clinic.test'));
        $this->identities = ['github' => self::identity('github', 'https://github.com', '42', 'anna@clinic.test'), 'gitlab' => self::identity('gitlab', 'https://gitlab.com', '7', 'anna@clinic.test')];
    }

    protected function tearDown(): void
    {
        $this->orm->shutdown();
    }

    #[Test]
    public function the_sign_in_page_offers_the_providers_that_are_set_up(): void
    {
        self::assertSame([
            ['says' => 'Continue with GitHub', 'path' => '/os/sign-in/github'],
            ['says' => 'Continue with GitLab', 'path' => '/os/sign-in/gitlab'],
        ], $this->signInPage($this->browser())['providers']);

        $page = $this->signInPage($this->browser(), '/os/app/notes?note=5');
        self::assertSame('/os/sign-in/github?next=%2Fos%2Fapp%2Fnotes%3Fnote%3D5', $page['providers'][0]['path'] ?? null);
    }

    /** The provider sends everybody to the one address it has: on another site the button would lead out of it. */
    #[Test]
    #[DataProvider('nowhere')]
    public function nobody_is_offered_one_where_it_could_not_come_back(string $url, string $host): void
    {
        $this->url = $url;
        $this->host = $host;
        $session = $this->browser();

        self::assertSame([], $this->signInPage($session)['providers']);
        self::assertSame('/os/login', $this->start($session, 'github')->getRedirectUrl());
        self::assertSame('Signing in that way is not available here.', $this->signInPage($this->later($session))['error']);
    }

    /** @return iterable<string, array{string, string}> */
    public static function nowhere(): iterable
    {
        yield 'no address is set' => ['', 'clinic.test'];
        yield 'the address is another site\'s' => [self::URL, 'school.test'];
        yield 'it is not encrypted' => ['http://clinic.example/os/sign-in/{provider}/callback', 'clinic.example'];
        yield 'it opens something else' => ['https://clinic.test/os/login/{provider}', 'clinic.test'];
        yield 'it is the same for all' => ['https://clinic.test/os/sign-in/callback', 'clinic.test'];
    }

    #[Test]
    public function the_doctor_says_what_is_wrong_with_the_address(): void
    {
        self::assertSame(DoctorStatus::Skip, OsExternalSignInDoctorCheck::verdict('')->status);
        self::assertSame(DoctorStatus::Pass, OsExternalSignInDoctorCheck::verdict(self::URL)->status);
        self::assertSame(DoctorStatus::Pass, OsExternalSignInDoctorCheck::verdict('http://localhost:9502/os/sign-in/{provider}/callback')->status, 'a development host');
        foreach (['http://clinic.example/os/sign-in/{provider}/callback', self::URL . '?x=1', self::URL . '/', 'https://clinic.test/{provider}', 'https://{provider}.test/os/sign-in/{provider}/callback', 'clinic.test'] as $url) {
            self::assertSame(DoctorStatus::Warn, OsExternalSignInDoctorCheck::verdict($url)->status, $url);
        }
    }

    #[Test]
    public function somebody_new_gets_an_account_and_lands_where_they_were_heading(): void
    {
        $this->identities['github'] = self::identity('github', 'https://github.com', '43', 'new@person.test');
        $session = $this->browser();

        $back = $this->through($session, 'github', '/os/app/notes');

        self::assertSame('/os/app/notes', $back->getRedirectUrl());
        self::assertSame('new@person.test', $this->signedIn($session)?->getEmail());
        self::assertSame('clinic', $this->signedIn($session)->getTenantId());

        // And from the next time on they just sign in, whatever registration says.
        $this->open = false;
        $later = $this->browser();
        self::assertSame('/os', $this->through($later, 'github')->getRedirectUrl());
        self::assertSame($this->signedIn($session)->getId(), $this->signedIn($later)?->getId());
    }

    #[Test]
    public function where_registration_is_closed_somebody_new_gets_none(): void
    {
        $this->open = false;
        $this->identities['github'] = self::identity('github', 'https://github.com', '43', 'new@person.test');
        $session = $this->browser();

        self::assertSame('/os/login', $this->through($session, 'github')->getRedirectUrl());

        self::assertNull($this->signedIn($session));
        self::assertNull($this->users->findByEmail('new@person.test', 'clinic'));
        self::assertSame('There is no account here with the address of that one, and this site does not take new accounts.', $this->signInPage($session = $this->later($session))['error']);
        self::assertNull($this->signInPage($this->later($session))['error'], 'said once');
    }

    /** The heart of it: the same address is a question, never an answer. */
    #[Test]
    public function an_account_with_that_address_is_asked_for_its_password_before_it_is_connected(): void
    {
        $session = $this->browser();

        self::assertSame('/os/sign-in', $this->through($session, 'github')->getRedirectUrl());
        self::assertNull($this->signedIn($session), 'nobody is signed in by the address');
        $page = $this->connectPage($session);
        self::assertSame(['Ada (anna@clinic.test)', 'anna@clinic.test', true], [$page['theirs'], $page['here'], $page['passwordAsked']]);
        // GitHub too: the account may be connected to another one there. Whether it is, or has a password, is not told.
        self::assertSame([['says' => 'Continue with GitHub', 'path' => '/os/sign-in/github'], ['says' => 'Continue with GitLab', 'path' => '/os/sign-in/gitlab']], $page['providers']);

        foreach (['' => 'Enter the password of the account here.', 'guess' => 'That is not the password of the account here.'] as $password => $said) {
            $refused = $this->answer($session, 'yes', $password);
            self::assertNull($refused->getRedirectUrl());
            self::assertSame($said, $refused->getRenderContext()['error']);
            self::assertNull($this->signedIn($session));
        }
        self::assertSame([], $this->accounts->of($this->anna()));
        self::assertSame([], $this->mails);

        self::assertSame('/os', $this->answer($session, 'yes', self::PASSWORD)->getRedirectUrl());
        self::assertSame(self::ANNA, $this->signedIn($session)?->getId());
        self::assertSame(['anna@clinic.test GitHub'], $this->mails, 'whoever owns the address learns of it');

        $later = $this->browser();
        self::assertSame('/os', $this->through($later, 'github')->getRedirectUrl());
        self::assertSame(self::ANNA, $this->signedIn($later)?->getId());
    }

    /** @return iterable<string, array{bool, string, string, string}> */
    public static function answers(): iterable
    {
        yield 'yes, with the password' => [false, 'yes', self::PASSWORD, '/os/app/notes?note=5'];
        yield 'yes, signed in' => [true, 'yes', '', '/os/app/notes?note=5'];
        yield 'not now' => [false, 'no', '', '/os/login?next=%2Fos%2Fapp%2Fnotes%3Fnote%3D5'];
        yield 'not now, signed in' => [true, 'no', '', '/os/app/notes?note=5'];
    }

    #[Test]
    #[DataProvider('answers')]
    public function the_question_is_on_the_way_to_where_they_were_heading(bool $signedIn, string $answer, string $password, string $to): void
    {
        $session = $this->browser();
        $this->through($session, 'github', '/os/app/notes?note=5');
        self::assertSame('/os/sign-in/gitlab?next=%2Fos%2Fapp%2Fnotes%3Fnote%3D5', $this->connectPage($session)['providers'][1]['path'] ?? null, 'another way goes there as well');
        if ($signedIn) {
            self::assertSame('/os/sign-in', $this->signInWith($session, 'anna@clinic.test', self::PASSWORD)->getRedirectUrl());
        }
        if ($password !== '') {
            self::assertNull($this->answer($session, $answer, 'guess')->getRedirectUrl(), 'asked once more');
        }

        self::assertSame($to, $this->answer($session, $answer, $password)->getRedirectUrl());

        self::assertNull($this->later($session)->getFlash(OsExternalSignInPages::SAID), 'they are where they were heading: nothing is left to say elsewhere');
        $this->admins()->signIn($session, $this->anna());
        $this->identities['gitlab'] = self::identity('gitlab', 'https://gitlab.com', '8', 'ada@elsewhere.test');
        $this->through($session, 'gitlab', connect: true);
        self::assertSame('/os', $this->answer($session, 'yes', self::PASSWORD)->getRedirectUrl(), 'and it was for that once');
    }

    /** She signed in, saw the question and walked away; her sign-in ended, and somebody else answers the page she left open. */
    #[Test]
    public function where_she_was_heading_is_not_for_whoever_sits_there_next(): void
    {
        $session = $this->browser();
        $this->through($session, 'github', '/os/app/notes?note=5');
        $this->signInWith($session, 'anna@clinic.test', self::PASSWORD);
        $this->signIns->endAll(self::ANNA, 'ended', new \DateTimeImmutable());

        self::assertSame('/os/login', $this->answer($session, 'no')->getRedirectUrl());
    }

    #[Test]
    public function another_sign_in_begun_and_given_up_does_not_change_where_she_was_heading(): void
    {
        $session = $this->browser();
        $this->through($session, 'github', '/os/app/notes?note=5');
        $this->cameBack($session, 'gitlab', self::state($this->start($session, 'gitlab', '/os/app/calendar')), '', 'access_denied');

        self::assertSame('/os/app/notes?note=5', $this->answer($session, 'yes', self::PASSWORD)->getRedirectUrl());
    }

    /** What a page asked for last, on the way to signing in, is where they go. */
    #[Test]
    public function the_sign_in_page_knows_better_where_they_are_heading(): void
    {
        foreach (['', '/os/app/notes?note=5'] as $before) {
            foreach (['yes', 'no'] as $answer) {
                $session = $this->browser();
                $this->through($session, 'github', $before);
                $this->signInWith($session, 'anna@clinic.test', self::PASSWORD, '/os/app/calendar');

                self::assertSame('/os/app/calendar', $this->answer($session, $answer)->getRedirectUrl());
                foreach ($this->accounts->of($this->anna()) as $way) {
                    $this->accounts->disconnect($this->anna(), $way->id);
                }
            }
        }
    }

    /** With a password the operator issued nothing but Settings opens, whatever they answer. */
    #[Test]
    public function not_now_leads_to_settings_with_a_password_somebody_issued(): void
    {
        $this->users->update($this->anna()->withPasswordIssuedByOperator(self::hash(self::PASSWORD)));
        $session = $this->browser();
        $this->through($session, 'github', '/os/app/notes?note=5');
        $this->signInWith($session, 'anna@clinic.test', self::PASSWORD);

        self::assertSame('/os/app/settings', $this->answer($session, 'no')->getRedirectUrl());
    }

    #[Test]
    public function an_answer_without_this_page_s_token_connects_nothing(): void
    {
        $session = $this->browser();
        $this->through($session, 'github');

        $refused = $this->answer($session, 'yes', self::PASSWORD, 'a token of another session');
        self::assertSame('This form expired. Please try again.', $refused->getRenderContext()['error']);
        $this->headers['Sec-Fetch-Site'] = 'cross-site';
        $this->answer($session, 'yes', self::PASSWORD);

        self::assertNull($this->signedIn($session));
        self::assertSame([], $this->accounts->of($this->anna()));
    }

    #[Test]
    public function not_now_forgets_it(): void
    {
        $session = $this->browser();
        $this->through($session, 'github');

        self::assertSame('/os/login', $this->answer($session, 'no')->getRedirectUrl());
        self::assertSame('/os/login', $this->connect($session)->getRenderContext()['goOn'] ?? null, 'nothing waits any more');

        self::assertSame('/os/login', $this->answer($session, 'yes', self::PASSWORD)->getRedirectUrl());
        self::assertNull($this->signedIn($session));
        self::assertSame([], $this->accounts->of($this->anna()));
    }

    #[Test]
    public function whoever_signs_in_to_the_account_another_way_is_asked_without_a_password(): void
    {
        $session = $this->browser();
        $this->through($session, 'github');

        self::assertSame('/os/sign-in', $this->signInWith($session, 'anna@clinic.test', self::PASSWORD)->getRedirectUrl());
        self::assertSame([], $this->accounts->of($this->anna()), 'signing in is not a yes');
        $page = $this->connectPage($session);
        self::assertSame([true, false, []], [$page['proven'], $page['passwordAsked'], $page['providers']]);

        self::assertSame('/os', $this->answer($session, 'yes')->getRedirectUrl());
        self::assertSame(['github'], array_column($this->accounts->of($this->anna()), 'provider'));
    }

    /** She signed in, saw the question and walked away; then her sessions ended, and somebody sits down there. */
    #[Test]
    public function what_she_proved_ends_with_her_sign_in(): void
    {
        $session = $this->browser();
        $this->through($session, 'github');
        $this->signInWith($session, 'anna@clinic.test', self::PASSWORD);
        self::assertTrue($this->connectPage($session)['proven']);

        $this->users->update($this->anna()->withPasswordHash(self::hash('another-password-of-hers')));

        self::assertNull($this->signedIn($session));
        self::assertSame('/os/login', $this->connect($session)->getRenderContext()['goOn'] ?? null, 'nothing waits there');
        self::assertSame('/os/login', $this->answer($session, 'yes')->getRedirectUrl());
        self::assertNull($this->signedIn($session));
        self::assertSame([], $this->accounts->of($this->anna()));
    }

    /** Nobody asked who is signed in before the provider's answer came: an ended session is settled there too. */
    #[Test]
    public function what_she_proved_is_gone_for_whoever_comes_through_her_provider(): void
    {
        $this->link(self::identity('github', 'https://github.com', '42', 'anna@clinic.test'), $this->anna());
        $session = $this->browser();
        $this->through($session, 'gitlab');
        $this->signInWith($session, 'anna@clinic.test', self::PASSWORD);
        self::assertTrue($this->connectPage($session)['proven']);

        $this->users->update($this->anna()->withPasswordHash(self::hash('another-password-of-hers')));

        $back = $this->through($session, 'github');
        self::assertSame('/os', $back->getRedirectUrl(), 'nothing waits there any more');
        self::assertSame('/os', $this->answer($session, 'yes')->getRedirectUrl());
        self::assertSame(['github'], array_column($this->accounts->of($this->anna()), 'provider'));
    }

    /** Ended from another browser after the callback saw it live and before the new sign-in began: nothing is between the two but this. */
    #[Test]
    public function what_she_proved_does_not_pass_to_the_next_sign_in_once_hers_was_ended(): void
    {
        foreach ([false, true] as $ended) {
            $session = $this->browser();
            $this->through($session, 'github');
            $this->signInWith($session, 'anna@clinic.test', self::PASSWORD);
            self::assertTrue($this->connectPage($session)['proven']);
            if ($ended) {
                $this->signIns->endAll(self::ANNA, 'ended', new \DateTimeImmutable());
            }

            $this->admins()->signIn($session, $this->anna());

            self::assertSame(!$ended, $this->admins()->asksToConnect($session));
        }
    }

    /** As the password change does: the session goes on, and nobody there was asked about what somebody else had begun. */
    #[Test]
    public function a_sign_in_without_the_password_proves_nothing(): void
    {
        $session = $this->browser();
        $this->admins()->signIn($session, $this->anna());
        $this->identities['github'] = self::identity('github', 'https://github.com', '66', 'thief@evil.test');
        $this->through($session, 'github', connect: true);

        $this->admins()->signIn($session, $this->anna());

        self::assertTrue($this->connectPage($session)['passwordAsked']);
        self::assertSame('Enter the password of the account here.', $this->answer($session, 'yes')->getRenderContext()['error']);
        self::assertSame([], $this->accounts->of($this->anna()));
    }

    /** Whoever knows the address can lock its password out, and would keep its owner out with it. */
    #[Test]
    public function wrong_passwords_do_not_keep_the_owner_from_coming_through_a_provider(): void
    {
        $this->through($session = $this->browser(), 'github');
        $this->answer($session, 'yes', self::PASSWORD);
        for ($i = 0; $i < 5; $i++) {
            $this->signInWith($this->browser(), 'anna@clinic.test', 'guess');
        }
        self::assertFalse($this->anna()->canAuthenticate(), 'locked');

        self::assertSame('/os', $this->through($later = $this->browser(), 'github')->getRedirectUrl());
        self::assertSame(self::ANNA, $this->signedIn($later)?->getId());
    }

    /** What waited for Anna is no business of whoever signs in next. */
    #[Test]
    public function whoever_signs_in_to_another_account_is_asked_nothing(): void
    {
        $session = $this->browser();
        $this->through($session, 'github');

        self::assertSame('/os', $this->signInWith($session, 'boris@clinic.test', self::PASSWORD)->getRedirectUrl());

        self::assertSame('/os/login', $this->connect($session)->getRenderContext()['goOn'] ?? null);
        self::assertSame([[], []], [$this->accounts->of($this->anna()), $this->accounts->of($this->boris())]);
    }

    /** Or the page would be a second place to guess one's password at, with a count of its own. */
    #[Test]
    public function passwords_guessed_there_count_with_those_of_the_sign_in_page(): void
    {
        $session = $this->browser();
        $this->through($session, 'github');
        for ($i = 0; $i < 5; $i++) {
            $this->signInWith($this->browser(), "nobody{$i}@clinic.test", 'guess');
        }
        for ($i = 0; $i < 5; $i++) {
            $this->answer($session, 'yes', 'guess');
        }

        $error = $this->answer($session, 'yes', self::PASSWORD)->getRenderContext()['error'];
        self::assertIsString($error);
        self::assertStringStartsWith('Too many failed sign-ins from your network.', $error);
        self::assertNull($this->signedIn($session));
    }

    /** @param ?string $connect the account it is begun for, in Settings */
    #[Test]
    #[DataProvider('refusals')]
    public function what_went_wrong_at_the_provider_is_said_where_it_was_begun(string $error, ?string $connect, string $backTo, string $said): void
    {
        $session = $this->browser();
        if ($connect !== null) {
            $this->admins()->signIn($session, $this->users->findById($connect) ?? self::fail());
        }
        $state = self::state($this->start($session, 'github', connect: $connect !== null));

        self::assertSame($backTo, $this->cameBack($session, 'github', $state, '', $error)->getRedirectUrl());
        self::assertSame($said, $this->later($session)->getFlash(OsExternalSignInPages::SAID));
    }

    /** @return iterable<string, array{string, ?string, string, string}> */
    public static function refusals(): iterable
    {
        yield 'they said no there' => ['access_denied', null, '/os/login', 'cancelled'];
        yield 'they said no there, from Settings' => ['access_denied', self::ANNA, '/os', 'cancelled'];
        yield 'it failed' => ['server_error', null, '/os/login', 'provider-failed'];
    }

    /** Words for every end there is: one without them would show its key. */
    #[Test]
    public function every_end_has_words(): void
    {
        $all = [...array_column(ExternalSignInRefusal::cases(), 'value'), 'no-account', 'not-let-in', 'taken', 'try-again', 'connected', 'too-many'];
        self::assertCount(11, $all);
        foreach ($all as $said) {
            $session = $this->browser();
            $session->flash(OsExternalSignInPages::SAID, $said);
            $page = $this->signInPage($this->later($session));
            $text = $page['error'] ?? $page['notice'];
            self::assertIsString($text, $said);
            self::assertNotSame('', $text, $said);
            self::assertStringNotContainsString('os.login.external', $text);
        }
    }

    /** A login of the attacker's, handed to somebody: they would work in the attacker's account. */
    #[Test]
    public function a_sign_in_begun_in_another_browser_or_by_another_site_signs_nobody_in(): void
    {
        $this->link($this->identities['github'], $this->anna());
        $state = self::state($this->start($this->browser(), 'github'));
        $victim = $this->browser();
        self::assertSame('/os/login', $this->cameBack($victim, 'github', $state)->getRedirectUrl());
        self::assertNull($this->signedIn($victim));

        $this->headers['Sec-Fetch-Site'] = 'cross-site';
        $sent = $this->start($victim, 'github');
        self::assertSame(['/os/login', false], [$sent->getRedirectUrl(), $sent->isRedirectExternal()], 'the page there lets them choose');
    }

    /** An open console is not enough: whoever finds it unattended would leave themselves a way in. */
    #[Test]
    public function a_signed_in_person_adds_a_way_from_settings_with_the_password(): void
    {
        $session = $this->browser();
        $this->admins()->signIn($session, $this->anna());
        // Their account there may have another address: they are here, and choose it.
        $this->identities['github'] = self::identity('github', 'https://github.com', '42', 'ada@elsewhere.test');

        self::assertSame('/os/sign-in', $this->through($session, 'github', connect: true)->getRedirectUrl());
        $page = $this->connectPage($session);
        self::assertSame([false, true, []], [$page['proven'], $page['passwordAsked'], $page['providers']], 'her password, and nothing else');
        self::assertSame([], $this->accounts->of($this->anna()));
        self::assertSame('/os', $this->answer($session, 'yes', self::PASSWORD)->getRedirectUrl());

        self::assertSame('connected', $this->later($session)->getFlash(OsExternalSignInPages::SAID));
        self::assertSame(['ada@elsewhere.test'], array_column($this->accounts->of($this->anna()), 'address'));
        self::assertSame(['anna@clinic.test GitHub'], $this->mails);

        $back = $this->through($session = $this->later($session), 'github', connect: true);
        self::assertSame(['/os', 'connected'], [$back->getRedirectUrl(), $this->later($session)->getFlash(OsExternalSignInPages::SAID)], 'again changes nothing');
        self::assertCount(1, $this->accounts->of($this->anna()));
    }

    /** They have no password to give: they show who they are as they always do. */
    #[Test]
    public function somebody_without_a_password_adds_a_way_by_signing_in_once_more(): void
    {
        $this->identities['github'] = self::identity('github', 'https://github.com', '43', 'new@person.test');
        $this->through($session = $this->browser(), 'github');
        self::assertSame('/os/sign-in', $this->through($session, 'gitlab', connect: true)->getRedirectUrl());
        $page = $this->connectPage($session);
        self::assertSame([false, false, [['says' => 'Continue with GitHub', 'path' => '/os/sign-in/github'], ['says' => 'Continue with GitLab', 'path' => '/os/sign-in/gitlab']]], [$page['proven'], $page['passwordAsked'], $page['providers']]);

        self::assertSame('/os/sign-in', $this->through($session, 'github')->getRedirectUrl());
        self::assertTrue($this->connectPage($session)['proven']);
        self::assertSame('/os', $this->answer($session, 'yes')->getRedirectUrl());

        self::assertEqualsCanonicalizing(['github', 'gitlab'], array_column($this->accounts->of($this->signedIn($session) ?? self::fail()), 'provider'));
        self::assertSame([], $this->accounts->of($this->anna()), 'whose address it has there');
    }

    #[Test]
    public function what_was_begun_for_one_account_is_not_finished_for_another(): void
    {
        $session = $this->browser();
        $this->admins()->signIn($session, $this->anna());
        $state = self::state($this->start($session, 'github', connect: true));
        $this->admins()->signIn($session, $this->boris());

        self::assertSame('/os/login', $this->cameBack($session, 'github', $state)->getRedirectUrl());

        self::assertSame([[], []], [$this->accounts->of($this->anna()), $this->accounts->of($this->boris())]);
    }

    #[Test]
    public function nobody_adds_a_way_without_being_signed_in_or_before_a_password_of_their_own(): void
    {
        self::assertSame('/os', $this->start($this->browser(), 'github', connect: true)->getRedirectUrl());

        $this->users->save(self::user('01900000-0000-7000-8000-000000000009', 'issued@clinic.test')->withPasswordIssuedByOperator(self::hash('issued')));
        $session = $this->browser();
        $this->admins()->signIn($session, $this->users->findByEmail('issued@clinic.test', 'clinic') ?? self::fail());
        $sent = $this->start($session, 'github', connect: true);
        self::assertSame(['/os', false], [$sent->getRedirectUrl(), $sent->isRedirectExternal()]);
    }

    #[Test]
    public function a_way_is_taken_away_by_its_owner_and_the_only_one_stays(): void
    {
        $this->link($this->identities['github'], $this->anna());
        $this->identities['gitlab'] = self::identity('gitlab', 'https://gitlab.com', '7', 'new@person.test');
        $nelly = $this->browser();
        $this->through($nelly, 'gitlab');
        $hers = $this->accounts->of($this->signedIn($nelly) ?? self::fail())[0];
        $annas = $this->accounts->of($this->anna())[0];
        $anna = $this->browser();
        $this->admins()->signIn($anna, $this->anna());

        self::assertSame(401, $this->end($this->browser(), $annas->id)->getStatusCode());
        self::assertSame(404, $this->end($anna, $hers->id)->getStatusCode(), 'another person\'s');
        self::assertSame(409, $this->end($nelly, $hers->id)->getStatusCode(), 'no password: it is the only way in');
        self::assertSame(200, $this->end($anna, $annas->id)->getStatusCode());

        self::assertSame([], $this->accounts->of($this->anna()));
        self::assertCount(1, $this->accounts->of($this->signedIn($nelly)));
    }

    #[Test]
    public function settings_lists_the_ways_and_what_can_be_added(): void
    {
        $words = new OsWords('en');
        $ways = $this->ways();
        $none = $ways->html($this->anna(), $words);
        self::assertStringContainsString('href="/os/sign-in/github?connect=1">Connect GitHub</a>', $none);
        self::assertStringNotContainsString('<ul', $none);

        $this->link(new ExternalIdentity('github', 'https://github.com', '42', 'ada@elsewhere.test', true, 'Ada <b>'), $this->anna());
        $one = $ways->html($this->anna(), $words, 'connected');
        self::assertStringContainsString('GitHub: Ada &lt;b&gt; (ada@elsewhere.test)', $one);
        self::assertStringContainsString('class="quiet end-way"', $one);
        self::assertStringContainsString('Connected. You can now sign in that way too.', $one);
        self::assertStringNotContainsString('Connect GitHub', $one);
        self::assertStringContainsString('Connect GitLab', $one);

        $this->identities['gitlab'] = self::identity('gitlab', 'https://gitlab.com', '7', 'new@person.test');
        $this->through($session = $this->browser(), 'gitlab');
        $only = $ways->html($this->signedIn($session) ?? self::fail(), $words);
        self::assertStringContainsString('The only way in', $only);
        self::assertStringNotContainsString('end-way', $only);

        $this->url = '';
        self::assertSame('', $this->ways()->html($this->boris(), $words), 'nothing to show, nothing to add');
        self::assertStringContainsString('github: Ada', $this->ways()->html($this->anna(), $words), 'what is connected is listed after the provider went away');
    }

    /** The address a provider sends back to names no language: a redirect's page is in the one the store holds. */
    #[Test]
    public function they_come_back_to_the_language_they_left_in(): void
    {
        $before = new \ReflectionClass(LocaleContextStore::class)->getStaticProperties();
        try {
            foreach ([[['en', 'uk'], 'uk'], [['en'], 'en']] as [$offered, $backIn]) {
                $session = self::browser();
                LocaleContextStore::setLocale('uk');
                $state = self::state($this->start($session, 'github'));
                LocaleContextStore::setSupportedLocales($offered); // a site that stopped speaking it meanwhile, too
                LocaleContextStore::setLocale('en');

                $back = $this->cameBack($session, 'github', $state, '', 'access_denied');

                self::assertSame('/os/login', $back->getRedirectUrl());
                self::assertSame($backIn, LocaleContextStore::getLocale());
            }
        } finally {
            foreach ($before as $property => $value) {
                new \ReflectionProperty(LocaleContextStore::class, $property)->setValue(null, $value);
            }
        }
    }

    /** The console goes on in the language of the page they began on, whatever a cookie says where the provider sends them back to. */
    #[Test]
    public function the_console_speaks_the_language_of_the_page_they_began_on(): void
    {
        $this->identities['gitlab'] = self::identity('gitlab', 'https://gitlab.com', '7', 'new@person.test');
        $this->whereTheAddressHasALanguage(function (): void {
            // By the address, over the cookie; and by the cookie, where the address names none.
            foreach ([['/uk/os/sign-in/gitlab', 'en'], ['/os/sign-in/gitlab', 'uk']] as [$path, $cookie]) {
                $this->languages = [];
                $this->cookies = [CookieLocaleResolver::DEFAULT_COOKIE_NAME => $cookie];
                $session = $this->browser();
                $this->open($path);
                $state = self::state($this->start($session, 'gitlab'));
                $this->open('/os/sign-in/gitlab/callback');

                $this->cameBack($session, 'gitlab', $state);

                self::assertNotNull($this->signedIn($session));
                self::assertSame([['locale', 'uk']], $this->languages, $path);
            }
        });
    }

    #[Test]
    public function so_it_does_after_a_password_at_the_sign_in_page_and_where_an_account_is_connected(): void
    {
        $this->whereTheAddressHasALanguage(function (): void {
            $this->open('/uk/os/login');
            $this->signInWith($this->browser(), 'anna@clinic.test', self::PASSWORD);
            self::assertSame([['locale', 'uk']], $this->languages);

            $this->languages = [];
            $session = $this->browser();
            $this->through($session, 'github');
            self::assertSame([], $this->languages, 'nobody is signed in yet');
            $this->open('/uk/os/sign-in');
            $this->answer($session, 'yes', self::PASSWORD);
            self::assertSame([['locale', 'uk']], $this->languages);
        });
    }

    private function open(string $path): void
    {
        $this->path = $path;
        LocaleContextStore::setLocale(str_starts_with($path, '/uk/') ? 'uk' : 'en');
    }

    private function whereTheAddressHasALanguage(\Closure $do): void
    {
        $before = new \ReflectionClass(LocaleContextStore::class)->getStaticProperties();
        try {
            LocaleContextStore::setSupportedLocales(['en', 'uk']);
            LocaleContextStore::setDefaultLocale('en');
            LocaleContextStore::setUrlPrefixEnabled(true);
            $do();
        } finally {
            foreach ($before as $property => $value) {
                new \ReflectionProperty(LocaleContextStore::class, $property)->setValue(null, $value);
            }
        }
    }

    // ---- what a browser does ----

    private function start(Session $session, string $provider, string $next = '', bool $connect = false): ResourceResponse
    {
        $payload = new OsExternalSignInPayload();
        $payload->setProvider($provider);
        $payload->setNext($next);
        $payload->setConnect($connect);

        return $this->handler(new OsExternalSignInHandler(), $session)->handle($payload, new ResourceResponse());
    }

    private function cameBack(Session $session, string $provider, string $state, string $code = 'c-1', string $error = ''): ResourceResponse
    {
        $payload = new OsExternalSignInCallbackPayload();
        $payload->setProvider($provider);
        $payload->setState($state);
        $payload->setCode($code);
        $payload->setError($error);

        return $this->handler(new OsExternalSignInCallbackHandler(), $session)->handle($payload, new ResourceResponse());
    }

    private function through(Session $session, string $provider, string $next = '', bool $connect = false): ResourceResponse
    {
        return $this->cameBack($session, $provider, self::state($this->start($session, $provider, $next, $connect)));
    }

    private static function state(ResourceResponse $sent): string
    {
        self::assertTrue($sent->isRedirectExternal(), 'sent to the provider');
        parse_str((string) parse_url((string) $sent->getRedirectUrl(), PHP_URL_QUERY), $query);
        self::assertSame(self::URL, str_replace(['/github/', '/gitlab/'], '/{provider}/', is_string($query['redirect_uri']) ? $query['redirect_uri'] : ''));

        return is_string($query['state']) ? $query['state'] : '';
    }

    private function connect(Session $session): OsConnectResource
    {
        return $this->handler(new OsConnectHandler(), $session)->handle(new OsConnectPayload(), new OsConnectResource());
    }

    /** @return array<string, mixed> */
    private function connectPage(Session $session): array
    {
        $page = $this->connect($session);
        self::assertNull($page->getRedirectUrl());
        self::assertSame(['no-store', 'DENY'], [$page->getHeaders()['Cache-Control'] ?? null, $page->getHeaders()['X-Frame-Options'] ?? null]);

        return $page->getRenderContext();
    }

    private function answer(Session $session, string $answer, string $password = '', ?string $token = null): OsConnectResource
    {
        $payload = new OsConnectSubmitPayload();
        $payload->setAnswer($answer);
        $payload->setPassword($password);
        $payload->setCsrfToken($token ?? self::formToken($session));

        return $this->handler(new OsConnectSubmitHandler(), $session)->handle($payload, new OsConnectResource());
    }

    private function signInWith(Session $session, string $email, string $password, string $next = ''): OsLoginResource
    {
        $payload = new OsLoginSubmitPayload();
        $payload->setNext($next);
        $payload->setEmail($email);
        $payload->setPassword($password);
        $payload->setCsrfToken(self::formToken($session));

        return $this->handler(new OsLoginSubmitHandler(), $session)->handle($payload, new OsLoginResource());
    }

    /** @return array<string, mixed> */
    private function signInPage(Session $session, string $next = ''): array
    {
        $payload = new OsLoginPayload();
        $payload->setNext($next);

        return $this->handler(new OsLoginHandler(), $session)->handle($payload, new OsLoginResource())->getRenderContext();
    }

    private function end(Session $session, string $id): ResourceResponse
    {
        $payload = new ExternalSignInEndPayload();
        $payload->setId($id);

        return $this->handler(new ExternalSignInEndHandler(), $session)->handle($payload, new ResourceResponse());
    }

    /** One of their ways already, whoever it is. */
    private function link(ExternalIdentity $identity, PlatformUser $user): void
    {
        $session = $this->browser();
        $this->accounts->connect($session, $identity, $user);
        $this->accounts->confirm($session, $this->tenants()->tryGet(), $user, self::PASSWORD);
        self::assertContains($identity->provider, array_column($this->accounts->of($user), 'provider'));
        $this->mails = [];
    }

    private function signedIn(Session $session): ?PlatformUser
    {
        return $this->admins()->currentHere($session);
    }

    // ---- the services ----

    /**
     * @template T of object
     * @param T $handler
     * @return T
     */
    private function handler(object $handler, Session $session): object
    {
        $policy = self::policy();
        $limiter = new RateLimiter();
        self::set($limiter, 'storage', $this->limits);
        self::set($limiter, 'request', new Request('POST', '/os/sign-in', [], [], [], ['remote_addr' => '203.0.113.7'], []));
        foreach ([
            'session' => $session, 'policy' => $policy, 'limiter' => $limiter, 'request' => new Request('GET', $this->path, $this->headers, [], [], ['request_uri' => $this->path], $this->cookies),
            'external' => $this->external(), 'accounts' => $this->accounts, 'admins' => $this->admins(), 'tenants' => $this->tenants(), 'signIn' => $this->signIn,
            'registration' => $this->registration(), 'authenticator' => $this->authenticator,
        ] as $property => $service) {
            if (property_exists($handler, $property)) {
                self::set($handler, $property, $service);
            }
        }

        return $handler;
    }

    private static function policy(): OsAuthPolicy
    {
        $policy = new OsAuthPolicy();
        self::set($policy, 'authFlag', 'required');
        self::set($policy, 'windowMode', WindowMode::Web);

        return $policy;
    }

    private function external(): OsExternalSignIn
    {
        $external = new OsExternalSignIn();
        self::set($external, 'url', $this->url);
        self::set($external, 'request', new Request('GET', '/os/login', ['Host' => $this->host], [], [], [], []));
        self::set($external, 'external', $this->signIn);
        self::set($external, 'policy', self::policy());

        return $external;
    }

    private function ways(): SettingsSignInWays
    {
        $ways = new SettingsSignInWays();
        self::set($ways, 'external', $this->external());
        self::set($ways, 'accounts', $this->accounts);

        return $ways;
    }

    private function admins(): OsAdminSession
    {
        $admins = new OsAdminSession();
        self::set($admins, 'users', $this->users);
        self::set($admins, 'tenants', $this->tenants());
        self::set($admins, 'external', $this->accounts);
        self::set($admins, 'signIns', $this->signIns);
        $preferences = new OsPreferences();
        self::set($preferences, 'settings', $this->createStub(SettingsStoreInterface::class));
        self::set($admins, 'preferences', $preferences);
        $claims = $this->createStub(PersonalSettingClaimsInterface::class);
        $claims->method('claimForUser')->willReturnCallback(function (string $module, string $key, mixed $expected, mixed $next): bool {
            $this->languages[] = [$key, $next];

            return true;
        });
        self::set($admins, 'claims', $claims);

        return $admins;
    }

    private function registration(): OsRegistration
    {
        return new class ($this->open) extends OsRegistration {
            public function __construct(private bool $open) {}
            public function isOpen(): bool { return $this->open; }
            public function site(): ?string { return 'clinic'; }
        };
    }

    private function tenants(): TenantContextStoreInterface
    {
        return new class implements TenantContextStoreInterface {
            public function get(): TenantContextInterface { return $this->tryGet(); }
            public function tryGet(): TenantContextInterface
            {
                return new class implements TenantContextInterface {
                    public function getTenantId(): string { return 'clinic'; }
                    public function isDefault(): bool { return false; }
                    public function getLayer(TenantLayerInterface $layer): ?TenantLayerValueInterface { return null; }
                    public function hasLayer(TenantLayerInterface $layer): bool { return false; }
                };
            }
            public function set(TenantContextInterface $context): void {}
            public function clear(): void {}
        };
    }

    private function provider(string $id, string $name, bool $configured = true): ExternalSignInProviderInterface
    {
        return new class ($id, $name, $configured, fn (): ExternalIdentity => $this->identities[$id]) implements ExternalSignInProviderInterface {
            public function __construct(private string $id, private string $name, private bool $configured, private \Closure $says) {}
            public function id(): string { return $this->id; }
            public function name(): string { return $this->name; }
            public function isConfigured(): bool { return $this->configured; }
            public function authorizationUrl(ExternalSignInAttempt $attempt): string
            {
                return "https://{$this->id}.test/authorize?" . http_build_query(['state' => $attempt->state, 'redirect_uri' => $attempt->redirectUri]);
            }
            public function identify(#[\SensitiveParameter] string $code, ExternalSignInAttempt $attempt): ExternalIdentity { return ($this->says)(); }
        };
    }

    private static function identity(string $provider, string $issuer, string $subject, string $email): ExternalIdentity
    {
        return new ExternalIdentity($provider, $issuer, $subject, $email, true, 'Ada');
    }

    private function anna(): PlatformUser
    {
        return $this->users->findById(self::ANNA) ?? self::fail('Anna is gone');
    }

    private function boris(): PlatformUser
    {
        return $this->users->findById(self::BORIS) ?? self::fail('Boris is gone');
    }

    private static function user(string $id, string $email): PlatformUser
    {
        return new PlatformUser(id: $id, email: $email, passwordHash: self::hash(self::PASSWORD), displayName: 'Somebody', tenantId: 'clinic', role: UserRole::Member, status: UserStatus::Active);
    }

    private static function hash(string $password): string
    {
        return password_hash($password, PASSWORD_BCRYPT, ['cost' => 4]);
    }

    private function browser(string $id = ''): Session
    {
        $stored = &$this->stored;

        return new Session($id === '' ? bin2hex(random_bytes(16)) : $id, new class ($stored) implements SessionHandlerInterface {
            /** @param array<string, array<string, mixed>> $stored */
            public function __construct(private array &$stored) {}
            public function read(string $sessionId): array { return $this->stored[$sessionId] ?? []; }
            public function write(string $sessionId, array $data, int $lifetimeSeconds = 3600): void { $this->stored[$sessionId] = $data; }
            public function destroy(string $sessionId): void { unset($this->stored[$sessionId]); }
        }, 'semitexa_session');
    }

    /** The same browser's next request: what one leaves to say, the next one reads. */
    private function later(Session $session): Session
    {
        $session->save();

        return $this->browser($session->getId());
    }

    private static function formToken(Session $session): string
    {
        $existing = $session->getPayload(CsrfToken::class);
        if ($existing->getValue() !== '') {
            return $existing->getValue();
        }
        $token = CsrfToken::generate();
        $session->setPayload($token);

        return $token->getValue();
    }

    private static function set(object $object, string $property, mixed $value): void
    {
        (new \ReflectionProperty($object, $property))->setValue($object, $value);
    }
}
