<?php

declare(strict_types=1);

namespace Semitexa\Os\Tests\Unit\Auth;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Csrf\CsrfToken;
use Semitexa\Core\Event\EventDispatcherInterface;
use Semitexa\Core\Http\PayloadHydrator;
use Semitexa\Core\Support\DoctorStatus;
use Semitexa\Core\Lifecycle\CurrentRequestStore;
use Semitexa\Core\Log\LoggerInterface;
use Semitexa\Core\RateLimit\InMemoryRateLimitStore;
use Semitexa\Core\RateLimit\RateLimiter;
use Semitexa\Core\RateLimit\RateLimitStorage;
use Semitexa\Core\Request;
use Semitexa\Core\Session\Session;
use Semitexa\Core\Session\SessionHandlerInterface;
use Semitexa\Core\Tenant\Layer\TenantLayerInterface;
use Semitexa\Core\Tenant\Layer\TenantLayerValueInterface;
use Semitexa\Core\Tenant\TenantContextInterface;
use Semitexa\Core\Tenant\TenantContextStoreInterface;
use Semitexa\Locale\Context\LocaleContextStore;
use Semitexa\Orm\Domain\Model\ConnectionConfig;
use Semitexa\Orm\OrmManager;
use Semitexa\Os\Application\Handler\PayloadHandler\OsLoginHandler;
use Semitexa\Os\Application\Handler\PayloadHandler\OsSignUpConfirmHandler;
use Semitexa\Os\Application\Handler\PayloadHandler\OsSignUpConfirmSubmitHandler;
use Semitexa\Os\Application\Handler\PayloadHandler\OsSignUpHandler;
use Semitexa\Os\Application\Handler\PayloadHandler\OsSignUpSubmitHandler;
use Semitexa\Os\Application\Handler\PayloadHandler\RegistrationUpdateHandler;
use Semitexa\Os\Application\Payload\Request\OsLoginPayload;
use Semitexa\Os\Application\Payload\Request\OsSignUpConfirmPayload;
use Semitexa\Os\Application\Payload\Request\OsSignUpConfirmSubmitPayload;
use Semitexa\Os\Application\Payload\Request\OsSignUpPayload;
use Semitexa\Os\Application\Payload\Request\OsSignUpSubmitPayload;
use Semitexa\Os\Application\Payload\Request\RegistrationUpdatePayload;
use Semitexa\Os\Application\Resource\Response\OsLoginResource;
use Semitexa\Os\Application\Resource\Response\OsSignUpResource;
use Semitexa\Os\Application\Service\OsAdminSession;
use Semitexa\Os\Application\Service\OsAuthPolicy;
use Semitexa\Os\Application\Service\OsRegistration;
use Semitexa\Os\Application\Service\OsRegistrationDoctorCheck;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Platform\Settings\Domain\Contract\SettingsStoreInterface;
use Semitexa\Platform\User\Application\Service\EmailVerificationTokenStore;
use Semitexa\Platform\User\Application\Service\PasswordHasher;
use Semitexa\Platform\User\Application\Service\PendingSignUpReaper;
use Semitexa\Platform\User\Application\Service\SignUpService;
use Semitexa\Platform\User\Domain\Contract\PlatformUserRepositoryInterface;
use Semitexa\Platform\User\Domain\Contract\SignUpMailerInterface;
use Semitexa\Platform\User\Domain\Enum\UserRole;
use Semitexa\Platform\User\Domain\Enum\UserStatus;
use Semitexa\Platform\User\Domain\Model\PlatformUser;
use Semitexa\Ssr\Application\Service\I18n\Translator;

/**
 * Self-registration on the console's own pages (tk-osbase-self-registration):
 * closed unless the site opens it, the same answer for every address, a limit
 * per client address, and a link that activates the account once.
 *
 * A real SignUpService over an in-memory SQLite token table: what is checked
 * is what the pages do with the service's answers.
 */
final class OsSignUpTest extends TestCase
{
    private const SITE = 'museum';
    private const PASSWORD = 'a long enough password';

    private OrmManager $orm;
    private SettingsStoreInterface $settings;
    /** @var array<string, PlatformUser> */
    private array $rows = [];
    /** @var list<array{kind: string, email: string, token: string}> */
    private array $mails = [];
    /** @var list<string> the language the request spoke when each mail was written */
    private array $mailedIn = [];
    private bool $mailerConfigured = true;
    private ?string $site = self::SITE;
    private string $verifyUrl = 'https://museum.example.test/os/signup/confirm?token={token}';
    private string $host = 'museum.example.test';

    protected function setUp(): void
    {
        $this->orm = new OrmManager(config: new ConnectionConfig(driver: 'sqlite', sqliteMemory: true));
        $this->orm->getAdapter()->execute(
            'CREATE TABLE platform_user_email_verification (
                token_hash CHAR(64) PRIMARY KEY, user_id VARCHAR(36) NOT NULL, tenant_id VARCHAR(64) NOT NULL,
                created_at DATETIME NOT NULL, expires_at DATETIME NOT NULL, used_at DATETIME NULL,
                credential_version INT NOT NULL DEFAULT 0
            )',
        );
        $this->settings = self::settingsStore();
    }

    protected function tearDown(): void
    {
        $this->orm->shutdown();
    }

    #[Test]
    public function while_registration_is_closed_the_pages_answer_404_and_sign_in_does_not_link_to_them(): void
    {
        $session = $this->session();
        $token = self::formToken($session);

        $form = $this->handler(new OsSignUpHandler(), $session)->handle(new OsSignUpPayload(), new OsSignUpResource());
        $submit = $this->handler(new OsSignUpSubmitHandler(), $session)->handle($this->signUp('anna@example.test', $token), new OsSignUpResource());
        $confirm = $this->handler(new OsSignUpConfirmHandler(), $session)->handle($this->link('some-token'), new OsSignUpResource());

        self::assertSame([404, 404, 404], [$form->getStatusCode(), $submit->getStatusCode(), $confirm->getStatusCode()]);
        self::assertSame('closed', $form->getRenderContext()['step'] ?? null);
        self::assertSame('', $form->getRenderContext()['csrfToken'] ?? null, 'no form, so no token and no session');
        self::assertSame([], $this->rows, 'nobody was signed up');
        self::assertSame([], $this->mails);
        self::assertNull($this->signInPage($session)->getRenderContext()['signUpPath'] ?? null);
    }

    #[Test]
    public function once_the_site_opens_it_the_sign_in_page_links_to_the_form(): void
    {
        $this->open();
        $session = $this->session();

        self::assertSame('/os/signup', $this->signInPage($session)->getRenderContext()['signUpPath'] ?? null);
        $form = $this->handler(new OsSignUpHandler(), $session)->handle(new OsSignUpPayload(), new OsSignUpResource());
        self::assertSame(200, $form->getStatusCode());
        self::assertSame(OsSignUpResource::FORM, $form->getRenderContext()['step'] ?? null);
    }

    #[Test]
    public function the_default_site_never_opens_registration_even_when_its_setting_says_open(): void
    {
        $this->open();
        $this->site = null;
        $session = $this->session();

        self::assertNull($this->signInPage($session)->getRenderContext()['signUpPath'] ?? null);
        self::assertSame(404, $this->handler(new OsSignUpHandler(), $session)->handle(new OsSignUpPayload(), new OsSignUpResource())->getStatusCode());
        self::assertSame('this is the default site; a member belongs to a site of its own', $this->registration()->whyClosed());
    }

    /**
     * The link leads to setting a password: https, unless the host is a local
     * development one; and it must open this site's confirmation page, or
     * every mail sent lands on a 404 (review, os#58).
     */
    #[Test]
    public function the_mailed_link_must_be_https_and_open_this_site_s_confirmation_page(): void
    {
        $this->host = 'museum.example.com';
        foreach ([
            'http://museum.example.com/os/signup/confirm?token={token}' => 'go over plain http to museum.example.com',
            'https://museum.example.com/signup/verify?token={token}' => 'open /signup/verify, but this site confirms at /os/signup/confirm',
            'https://museum.example.com/os/signup/confirm/?token={token}' => 'open /os/signup/confirm/, but this site confirms at /os/signup/confirm',
            'https://museum.example.com/os/signup/confirm?x=1#token={token}' => 'do not carry the token as ?token={token}',
            'https://museum.example.com/os/signup/confirm?token=%7Btoken%7D#token={token}' => 'do not carry the token as ?token={token}',
            'https://museum.example.com/os/signup/confirm?token=probe-token-1&unused={token}' => 'do not carry the token as ?token={token}',
        ] as $url => $why) {
            $this->verifyUrl = $url;
            $body = json_decode((string) $this->toggle(true)->getContent(), true);
            self::assertIsArray($body);
            self::assertStringContainsString($why, self::text($body['error'] ?? null), $url);
            self::assertSame(DoctorStatus::Warn, OsRegistrationDoctorCheck::verdict($url)->status, $url);
        }
        self::assertNull($this->settings->get('os', 'registration.open'));

        // Plain http on a local development host is fine.
        $this->host = 'museum.test';
        $this->verifyUrl = 'http://museum.test/os/signup/confirm?token={token}';
        self::assertSame(['ok' => true, 'open' => true, 'why' => null], json_decode((string) $this->toggle(true)->getContent(), true));
    }

    /**
     * A link of another site's member is no link here, though both sites run
     * the confirmation page: the page passes its site (review, os#58).
     */
    #[Test]
    public function a_link_of_another_site_s_member_activates_nothing_here(): void
    {
        $this->open();
        $session = $this->session();
        $this->handler(new OsSignUpSubmitHandler(), $session)->handle($this->signUp('anna@example.test', self::formToken($session)), new OsSignUpResource());
        $anna = array_values($this->rows)[0];
        $link = $this->mails[0]['token'];

        $this->site = 'clinic';
        $this->open();
        $there = $this->handler(new OsSignUpConfirmSubmitHandler(), $session)->handle($this->confirm($link, self::PASSWORD, self::formToken($session)), new OsSignUpResource());

        self::assertSame('This link no longer works. Sign up again for a new one.', $there->getRenderContext()['error'] ?? null);
        self::assertSame(UserStatus::Pending, $this->rows[$anna->getId()]->getStatus());
    }

    #[Test]
    public function a_new_address_is_a_pending_member_with_one_link_and_the_link_activates_it_once(): void
    {
        $this->open();
        $session = $this->session();

        $sent = $this->handler(new OsSignUpSubmitHandler(), $session)->handle($this->signUp('anna@example.test', self::formToken($session)), new OsSignUpResource());

        self::assertSame(OsSignUpResource::SENT, $sent->getRenderContext()['step'] ?? null);
        self::assertCount(1, $this->rows);
        $anna = array_values($this->rows)[0];
        self::assertSame([UserStatus::Pending, UserRole::Member, self::SITE], [$anna->getStatus(), $anna->getRole(), $anna->getTenantId()]);
        self::assertSame(['link'], array_column($this->mails, 'kind'));
        $link = $this->mails[0]['token'];
        self::assertNotSame('', $link);

        $page = $this->handler(new OsSignUpConfirmHandler(), $session)->handle($this->link($link), new OsSignUpResource());
        self::assertSame([OsSignUpResource::CONFIRM, $link], [$page->getRenderContext()['step'] ?? null, $page->getRenderContext()['token'] ?? null]);
        self::assertSame(UserStatus::Pending, $this->rows[$anna->getId()]->getStatus(), 'opening the link changes nothing');

        $confirm = $this->handler(new OsSignUpConfirmSubmitHandler(), $session);
        $wrong = $confirm->handle($this->confirm($link, 'not the password at all', self::formToken($session)), new OsSignUpResource());
        self::assertSame('That is not the password you signed up with.', $wrong->getRenderContext()['error'] ?? null);
        self::assertSame(UserStatus::Pending, $this->rows[$anna->getId()]->getStatus());

        $done = $confirm->handle($this->confirm($link, self::PASSWORD, self::formToken($session)), new OsSignUpResource());
        self::assertSame(OsSignUpResource::DONE, $done->getRenderContext()['step'] ?? null);
        self::assertSame(UserStatus::Active, $this->rows[$anna->getId()]->getStatus());

        $again = $confirm->handle($this->confirm($link, self::PASSWORD, self::formToken($session)), new OsSignUpResource());
        self::assertSame(OsSignUpResource::FORM, $again->getRenderContext()['step'] ?? null);
        self::assertSame('This link no longer works. Sign up again for a new one.', $again->getRenderContext()['error'] ?? null);
        self::assertSame(UserStatus::Active, $this->rows[$anna->getId()]->getStatus());
    }

    /** On a site whose default language is another: the page is in the person's, and so is what it mails. */
    #[Test]
    public function the_mail_is_written_in_the_language_of_the_page(): void
    {
        $this->open();
        $this->rows['u-bob'] = new PlatformUser(id: 'u-bob', email: 'bob@example.test', passwordHash: 'x', tenantId: self::SITE, role: UserRole::Member);
        $session = $this->session();
        // One for the process each: they go back as they were, unset included.
        $shared = [];
        foreach ([Translator::class, LocaleContextStore::class] as $class) {
            $shared[$class] = new \ReflectionClass($class)->getStaticProperties();
        }
        [$request, $override] = [CurrentRequestStore::get(), getenv('SEMITEXA_OS_LOCALE')];
        try {
            putenv('SEMITEXA_OS_LOCALE');
            Translator::setPackageLocaleDirs(['os' => dirname(__DIR__, 3) . '/src/Application/View/locales']);
            LocaleContextStore::setLocale('en');
            CurrentRequestStore::set(new Request('POST', '/os/signup', ['Accept-Language' => 'uk-UA,uk;q=0.9'], [], [], [], []));
            $handler = $this->handler(new OsSignUpSubmitHandler(), $session);
            foreach (['anna@example.test', 'bob@example.test'] as $address) {
                $page = $handler->handle($this->signUp($address, self::formToken($session)), new OsSignUpResource());

                self::assertSame('uk', $page->getRenderContext()['lang'] ?? null);
            }

            self::assertSame(['link', 'notice'], array_column($this->mails, 'kind'));
            self::assertSame(['uk', 'uk'], $this->mailedIn);
            self::assertSame('en', LocaleContextStore::getLocale(), 'the request goes on in its own');
        } finally {
            $request === null ? CurrentRequestStore::clear() : CurrentRequestStore::set($request);
            putenv($override === false ? 'SEMITEXA_OS_LOCALE' : "SEMITEXA_OS_LOCALE={$override}");
            foreach ($shared as $class => $properties) {
                foreach ($properties as $property => $value) {
                    new \ReflectionProperty($class, $property)->setValue(null, $value);
                }
            }
        }
    }

    #[Test]
    public function an_address_that_has_an_account_gets_the_answer_a_new_one_gets(): void
    {
        $this->open();
        $this->rows['u-bob'] = new PlatformUser(id: 'u-bob', email: 'bob@example.test', passwordHash: 'x', tenantId: self::SITE, role: UserRole::Member);
        $session = $this->session();
        $token = self::formToken($session);
        $handler = $this->handler(new OsSignUpSubmitHandler(), $session);

        $existing = $handler->handle($this->signUp('bob@example.test', $token, 'Bob'), new OsSignUpResource());
        $new = $handler->handle($this->signUp('cleo@example.test', $token, 'Bob'), new OsSignUpResource());

        self::assertSame(OsSignUpResource::SENT, $new->getRenderContext()['step'] ?? null);
        self::assertSame(
            [$new->getStatusCode(), $new->getRenderContext(), $new->getHeaders()],
            [$existing->getStatusCode(), $existing->getRenderContext(), $existing->getHeaders()],
        );
        self::assertCount(1, array_filter($this->rows, static fn (PlatformUser $u): bool => $u->getEmail() === 'bob@example.test'), 'no second account');
    }

    #[Test]
    public function past_the_limit_one_client_address_gets_429_and_no_mail(): void
    {
        $this->open();
        $session = $this->session();
        $token = self::formToken($session);
        $handler = $this->handler(new OsSignUpSubmitHandler(), $session);

        foreach (range(1, 5) as $i) {
            self::assertSame(200, $handler->handle($this->signUp("person{$i}@example.test", $token), new OsSignUpResource())->getStatusCode());
        }
        self::assertCount(5, $this->mails);

        $refused = $handler->handle($this->signUp('person6@example.test', $token), new OsSignUpResource());

        self::assertSame(429, $refused->getStatusCode());
        self::assertMatchesRegularExpression('/^Too many tries from your network\. Try again in [1-9]\d* min\.$/', self::text($refused->getRenderContext()['error'] ?? null));
        self::assertCount(5, $this->mails, 'no mail for the refused one');
        self::assertCount(5, $this->rows);
    }

    #[Test]
    public function a_form_without_the_page_s_token_signs_nobody_up(): void
    {
        $this->open();
        $session = $this->session();
        self::formToken($session);

        $forged = $this->handler(new OsSignUpSubmitHandler(), $session)->handle($this->signUp('anna@example.test', 'forged'), new OsSignUpResource());

        self::assertSame('This form expired. Please try again.', $forged->getRenderContext()['error'] ?? null);
        self::assertSame([], $this->rows);
        self::assertSame([], $this->mails);
    }

    #[Test]
    public function two_different_passwords_are_refused_before_anything_is_made(): void
    {
        $this->open();
        $session = $this->session();
        $payload = $this->signUp('anna@example.test', self::formToken($session), 'Anna');
        $payload->setPasswordConfirm('another long password');

        $refused = $this->handler(new OsSignUpSubmitHandler(), $session)->handle($payload, new OsSignUpResource());

        self::assertSame(['The two passwords differ.', 'Anna', 'anna@example.test'], [
            $refused->getRenderContext()['error'] ?? null,
            $refused->getRenderContext()['name'] ?? null,
            $refused->getRenderContext()['email'] ?? null,
        ]);
        self::assertArrayNotHasKey('password', $refused->getRenderContext());
        self::assertSame([], $this->rows);
    }

    #[Test]
    public function without_a_mailer_opening_registration_is_refused_and_says_so(): void
    {
        $this->mailerConfigured = false;

        $answer = $this->toggle(true);

        self::assertSame(422, $answer->getStatusCode());
        $body = json_decode((string) $answer->getContent(), true);
        self::assertIsArray($body);
        self::assertFalse($body['ok'] ?? null);
        self::assertStringContainsString('no mailer is configured', self::text($body['error'] ?? null));
        self::assertNull($this->settings->get('os', 'registration.open'), 'nothing was written');
        self::assertStringContainsString('PLATFORM_USER_VERIFY_URL', OsRegistrationDoctorCheck::verdict('')->message);
        self::assertStringContainsString('only on the site at museum.example.test', OsRegistrationDoctorCheck::verdict('https://museum.example.test/os/signup/confirm?token={token}')->message);
    }

    /**
     * The built-in mailer's link names one host for the install: a second
     * site opened would mail its people a link to the first one (Fable).
     */
    #[Test]
    public function only_the_site_the_mailed_link_comes_back_to_can_open_registration(): void
    {
        $this->host = 'clinic.example.test';

        $answer = $this->toggle(true);

        self::assertSame(422, $answer->getStatusCode());
        $body = json_decode((string) $answer->getContent(), true);
        self::assertIsArray($body);
        self::assertStringContainsString('the confirmation links go to museum.example.test, not to this site (clinic.example.test)', self::text($body['error'] ?? null));

        // Opened before the link moved: the pages close all the same.
        $this->open();
        $session = $this->session();
        self::assertSame(404, $this->handler(new OsSignUpHandler(), $session)->handle(new OsSignUpPayload(), new OsSignUpResource())->getStatusCode());
        self::assertNull($this->signInPage($session)->getRenderContext()['signUpPath'] ?? null);
    }

    #[Test]
    public function an_admin_opens_and_closes_it(): void
    {
        self::assertSame(['ok' => true, 'open' => true, 'why' => null], json_decode((string) $this->toggle(true)->getContent(), true));
        self::assertSame('1', $this->settings->get('os', 'registration.open'));
        self::assertSame(['ok' => true, 'open' => false, 'why' => null], json_decode((string) $this->toggle(false)->getContent(), true));
        self::assertSame('0', $this->settings->get('os', 'registration.open'));
    }

    /** Review, os#123: what the database says is no refusal; caught as one, it stood under the switch in English. */
    #[Test]
    public function what_fails_inside_is_not_shown_as_the_reason_of_a_refusal(): void
    {
        $this->settings = $this->createStub(SettingsStoreInterface::class);
        $this->settings->method('set')->willThrowException(new \RuntimeException('SQLSTATE[HY000]: General error: 1205 Lock wait timeout exceeded'));

        $this->expectExceptionMessage('Lock wait timeout exceeded');
        $this->toggle(true);
    }

    /**
     * Opened, then the mailer went away: Settings must still show it opened and
     * let it be closed, or it reopens by itself when the mailer is back (review, os#58).
     */
    #[Test]
    public function a_site_opened_before_its_mailer_went_away_can_still_close_it(): void
    {
        $this->open();
        $this->mailerConfigured = false;

        self::assertSame(['ok' => true, 'open' => false, 'why' => 'no mailer is configured, so no confirmation link would reach anyone'], json_decode((string) $this->toggle(false)->getContent(), true));
        self::assertSame('0', $this->settings->get('os', 'registration.open'));
    }

    /**
     * Through the hydrator, as a request arrives: the link's token comes in the
     * query, and core takes a #[\SensitiveParameter] value from a body only, so
     * every mailed link answered 404 (review, os#58). The forms' own field names too.
     */
    #[Test]
    public function the_pages_read_what_the_link_and_the_forms_send(): void
    {
        $link = PayloadHydrator::hydrate(new OsSignUpConfirmPayload(), new Request('GET', '/os/signup/confirm?token=abc123', [], ['token' => 'abc123'], [], [], []));
        self::assertInstanceOf(OsSignUpConfirmPayload::class, $link);
        self::assertSame('abc123', $link->getToken());

        $form = PayloadHydrator::hydrate(new OsSignUpSubmitPayload(), new Request('POST', '/os/signup', ['Content-Type' => 'application/x-www-form-urlencoded'], [], [
            'name' => 'Anna', 'email' => 'anna@example.test', 'password' => self::PASSWORD, 'password_confirm' => self::PASSWORD, 'csrf_token' => 'tok',
        ], [], []));
        self::assertInstanceOf(OsSignUpSubmitPayload::class, $form);
        self::assertSame(['Anna', 'anna@example.test', self::PASSWORD, self::PASSWORD, 'tok'], [$form->getName(), $form->getEmail(), $form->getPassword(), $form->getPasswordConfirm(), $form->getCsrfToken()]);

        $confirm = PayloadHydrator::hydrate(new OsSignUpConfirmSubmitPayload(), new Request('POST', '/os/signup/confirm', ['Content-Type' => 'application/x-www-form-urlencoded'], [], [
            'token' => 'abc123', 'password' => self::PASSWORD, 'csrf_token' => 'tok',
        ], [], []));
        self::assertInstanceOf(OsSignUpConfirmSubmitPayload::class, $confirm);
        self::assertSame(['abc123', self::PASSWORD, 'tok'], [$confirm->getToken(), $confirm->getPassword(), $confirm->getCsrfToken()]);

        // The password never from the URL: the confirmation form's stays body-only.
        $leaked = PayloadHydrator::hydrate(new OsSignUpConfirmSubmitPayload(), new Request('POST', '/os/signup/confirm?password=x', [], ['password' => 'from-the-url'], [], [], []));
        self::assertInstanceOf(OsSignUpConfirmSubmitPayload::class, $leaked);
        self::assertSame('', $leaked->getPassword());
    }

    private function open(): void
    {
        $this->settings->set('os', 'registration.open', '1');
    }

    private function toggle(bool $open): ResourceResponse
    {
        $payload = new RegistrationUpdatePayload();
        $payload->setOpen($open);
        $handler = new RegistrationUpdateHandler();
        self::set($handler, 'registration', $this->registration());

        return $handler->handle($payload, new ResourceResponse());
    }

    private function signInPage(Session $session): OsLoginResource
    {
        $policy = new OsAuthPolicy();
        self::set($policy, 'authFlag', 'required');
        $admins = new OsAdminSession();
        $handler = new OsLoginHandler();
        foreach (['session' => $session, 'policy' => $policy, 'admins' => $admins, 'registration' => $this->registration()] as $property => $value) {
            self::set($handler, $property, $value);
        }

        return $handler->handle(new OsLoginPayload(), new OsLoginResource());
    }

    /**
     * @template T of object
     * @param T $handler
     * @return T
     */
    private function handler(object $handler, Session $session): object
    {
        $policy = new OsAuthPolicy();
        self::set($policy, 'authFlag', 'required');
        $storage = new RateLimitStorage();
        $storage->use(new InMemoryRateLimitStore());
        $limiter = new RateLimiter();
        self::set($limiter, 'storage', $storage);
        self::set($limiter, 'request', new Request('POST', '/os/signup', [], [], [], ['remote_addr' => '203.0.113.7'], []));
        $wiring = ['session' => $session, 'registration' => $this->registration(), 'policy' => $policy, 'limiter' => $limiter];
        if (property_exists($handler, 'signUp')) {
            $wiring['signUp'] = $this->signUpService();
        }
        foreach ($wiring as $property => $value) {
            self::set($handler, $property, $value);
        }

        return $handler;
    }

    private function registration(): OsRegistration
    {
        $registration = new OsRegistration();
        $site = $this->site;
        self::set($registration, 'settings', $this->settings);
        self::set($registration, 'verifyUrl', $this->verifyUrl);
        self::set($registration, 'request', new Request('GET', '/os/signup', ['Host' => $this->host], [], [], [], []));
        self::set($registration, 'signUp', $this->signUpService());
        self::set($registration, 'tenants', new class ($site) implements TenantContextStoreInterface {
            public function __construct(private ?string $site) {}
            public function get(): TenantContextInterface { return $this->tryGet(); }
            public function tryGet(): TenantContextInterface
            {
                $site = $this->site;

                return new class ($site) implements TenantContextInterface {
                    public function __construct(private ?string $site) {}
                    public function getTenantId(): string { return $this->site ?? 'default'; }
                    public function isDefault(): bool { return $this->site === null; }
                    public function getLayer(TenantLayerInterface $layer): ?TenantLayerValueInterface { return null; }
                    public function hasLayer(TenantLayerInterface $layer): bool { return false; }
                };
            }
            public function set(TenantContextInterface $context): void {}
            public function clear(): void {}
        });

        return $registration;
    }

    private function signUpService(): SignUpService
    {
        $service = new SignUpService();
        $hasher = new PasswordHasher();
        // The cheapest Argon2 cost: the test is about the pages, not the hash.
        self::set($hasher, 'memoryKb', 8);
        self::set($hasher, 'timeCost', 1);
        $tokens = new EmailVerificationTokenStore();
        self::set($tokens, 'orm', $this->orm);
        self::set($service, 'users', $this->users());
        self::set($service, 'hasher', $hasher);
        self::set($service, 'tokens', $tokens);
        self::set($service, 'orm', $this->orm);
        self::set($service, 'mailer', new class ($this->mails, $this->mailedIn, $this->mailerConfigured) implements SignUpMailerInterface {
            /**
             * @param list<array{kind: string, email: string, token: string}> $mails
             * @param list<string> $mailedIn
             */
            public function __construct(public array &$mails, public array &$mailedIn, private bool $configured) {}
            public function isConfigured(): bool { return $this->configured; }
            public function sendVerificationLink(PlatformUser $user, string $token, \DateTimeImmutable $expiresAt): void
            {
                $this->mails[] = ['kind' => 'link', 'email' => $user->getEmail(), 'token' => $token];
                $this->mailedIn[] = LocaleContextStore::getLocale();
            }
            public function sendAlreadyRegistered(PlatformUser $user): void
            {
                $this->mails[] = ['kind' => 'notice', 'email' => $user->getEmail(), 'token' => ''];
                $this->mailedIn[] = LocaleContextStore::getLocale();
            }
        });
        self::set($service, 'reaper', new class () extends PendingSignUpReaper {
            public function reap(\DateTimeImmutable $now): int { return 0; }
        });
        self::set($service, 'events', new class () implements EventDispatcherInterface {
            /** @param array<string, mixed> $payload */
            public function create(string $eventClass, array $payload): object { throw new \LogicException('not used'); }
            public function dispatch(object $event): void {}
            public function addPostDispatchHook(callable $hook): void {}
        });
        self::set($service, 'logger', new class () implements LoggerInterface {
            public function error(string $message, array $context = []): void { throw new \LogicException('logged: ' . $message); }
            public function critical(string $message, array $context = []): void {}
            public function warning(string $message, array $context = []): void {}
            public function info(string $message, array $context = []): void {}
            public function notice(string $message, array $context = []): void {}
            public function debug(string $message, array $context = []): void {}
        });
        self::set($service, 'ttlSeconds', 86400);
        self::set($service, 'maxMails', 3);
        self::set($service, 'windowSeconds', 3600);

        return $service;
    }

    private function users(): PlatformUserRepositoryInterface
    {
        return new class ($this->rows) implements PlatformUserRepositoryInterface {
            /** @param array<string, PlatformUser> $rows */
            public function __construct(private array &$rows) {}
            public function findById(string $id): ?PlatformUser { return $this->rows[$id] ?? null; }
            public function findByEmail(string $email, ?string $tenantId = null): ?PlatformUser
            {
                foreach ($this->rows as $user) {
                    if ($user->getEmail() === $email && ($tenantId === null || $user->getTenantId() === $tenantId)) {
                        return $user;
                    }
                }

                return null;
            }
            public function findAll(?string $tenantId = null, bool $includeDisabled = false): array { return array_values($this->rows); }
            public function save(PlatformUser $user): void { $this->rows[$user->getId()] = $user; }
            public function update(PlatformUser $user): void { $this->rows[$user->getId()] = $user; }
            public function delete(string $id): void { unset($this->rows[$id]); }
        };
    }

    private function signUp(string $email, string $token, string $name = ''): OsSignUpSubmitPayload
    {
        $payload = new OsSignUpSubmitPayload();
        $payload->setName($name);
        $payload->setEmail($email);
        $payload->setPassword(self::PASSWORD);
        $payload->setPasswordConfirm(self::PASSWORD);
        $payload->setCsrfToken($token);

        return $payload;
    }

    private function link(string $token): OsSignUpConfirmPayload
    {
        $payload = new OsSignUpConfirmPayload();
        $payload->setToken($token);

        return $payload;
    }

    private function confirm(string $link, string $password, string $token): OsSignUpConfirmSubmitPayload
    {
        $payload = new OsSignUpConfirmSubmitPayload();
        $payload->setToken($link);
        $payload->setPassword($password);
        $payload->setCsrfToken($token);

        return $payload;
    }

    private function session(): Session
    {
        return new Session(bin2hex(random_bytes(16)), new class implements SessionHandlerInterface {
            public function read(string $sessionId): array { return []; }
            public function write(string $sessionId, array $data, int $lifetimeSeconds = 3600): void {}
            public function destroy(string $sessionId): void {}
        }, 'semitexa_session');
    }

    /** What a page puts in its form: one token per session, the same on every page. */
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

    private static function settingsStore(): SettingsStoreInterface
    {
        return new class implements SettingsStoreInterface {
            /** @var array<string, mixed> */
            private array $values = [];
            public function get(string $moduleKey, string $key): mixed { return $this->values[$moduleKey . '.' . $key] ?? null; }
            public function set(string $moduleKey, string $key, mixed $value): void { $this->values[$moduleKey . '.' . $key] = $value; }
            public function getForUser(string $moduleKey, string $key, string $userId): mixed { return null; }
            public function setForUser(string $moduleKey, string $key, mixed $value, string $userId): void {}
            public function claim(string $moduleKey, string $key, mixed $expected, mixed $next): bool { return false; }
            public function getAll(string $moduleKey): array { return $this->values; }
            /** @return array<string, mixed> */
            public function getAllForUser(string $moduleKey, string $userId): array { return []; }
            public function remove(string $moduleKey, string $key): void { unset($this->values[$moduleKey . '.' . $key]); }
            public function removeForUser(string $moduleKey, string $key, string $userId): void {}
            public function has(string $moduleKey, string $key): bool { return isset($this->values[$moduleKey . '.' . $key]); }
            public function hasForUser(string $moduleKey, string $key, string $userId): bool { return false; }
        };
    }

    private static function text(mixed $value): string
    {
        self::assertIsString($value);

        return $value;
    }

    private static function set(object $object, string $property, mixed $value): void
    {
        (new \ReflectionProperty($object, $property))->setValue($object, $value);
    }
}
