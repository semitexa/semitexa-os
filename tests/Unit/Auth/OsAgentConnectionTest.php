<?php

declare(strict_types=1);

namespace Semitexa\Os\Tests\Unit\Auth;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Api\Application\Db\MySQL\Repository\MachineCredentialRepository;
use Semitexa\Api\Application\Db\MySQL\Repository\OAuthAuthorizationCodeRepository;
use Semitexa\Api\Application\Db\MySQL\Repository\OAuthClientRepository;
use Semitexa\Api\Application\Service\Credential\MachineCredentialIssuer;
use Semitexa\Api\Application\Service\OAuth\OAuthAuthorizationCodes;
use Semitexa\Api\Application\Service\OAuth\OAuthAuthorizeRequestValidator;
use Semitexa\Api\Domain\Contract\OAuthClientRepositoryInterface;
use Semitexa\Api\Domain\Model\OAuthClient;
use Semitexa\Core\Discovery\DiscoveredRoute;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Core\HttpResponse;
use Semitexa\Core\Pipeline\ResponseRenderer;
use Semitexa\Core\Request;
use Semitexa\Core\Session\SessionInterface;
use Semitexa\Core\Tenant\DefaultTenantContext;
use Semitexa\Core\Tenant\Layer\OrganizationValue;
use Semitexa\Core\Tenant\TenantContextInterface;
use Semitexa\Core\Tenant\TenantContextStoreInterface;
use Semitexa\Locale\Context\LocaleContextStore;
use Semitexa\Orm\Domain\Model\ConnectionConfig;
use Semitexa\Orm\OrmManager;
use Semitexa\Os\Application\Handler\PayloadHandler\AgentAnswerHandler;
use Semitexa\Os\Application\Handler\PayloadHandler\AgentAskHandler;
use Semitexa\Os\Application\Handler\PayloadHandler\OsShellHandler;
use Semitexa\Os\Application\Payload\Request\AgentAnswerPayload;
use Semitexa\Os\Application\Payload\Request\AgentAskPayload;
use Semitexa\Os\Application\Payload\Request\OsShellPayload;
use Semitexa\Os\Application\Payload\Session\OsAgentRequestSegment;
use Semitexa\Os\Application\Resource\Response\OsShellResource;
use Semitexa\Os\Application\Service\InputLayoutStore;
use Semitexa\Os\Application\Service\OsAdminSession;
use Semitexa\Os\Application\Service\OsAgentConnection;
use Semitexa\Os\Application\Service\OsAgentRedirect;
use Semitexa\Os\Application\Service\OsAuthPolicy;
use Semitexa\Os\Application\Service\OsConsoleAccess;
use Semitexa\Os\Application\Service\OsPersonalTokens;
use Semitexa\Os\Application\Service\OsPreferences;
use Semitexa\Os\Application\Service\OsSkillScope;
use Semitexa\Os\Application\Service\OsWords;
use Semitexa\Os\Domain\Enum\WindowMode;
use Semitexa\Platform\Settings\Domain\Contract\SettingsStoreInterface;
use Semitexa\Platform\User\Application\Service\ActingAsUser;
use Semitexa\Platform\User\Application\Service\SecurityJournal;
use Semitexa\Platform\User\Auth\UserPrincipal;
use Semitexa\Platform\User\Domain\Contract\PlatformUserRepositoryInterface;
use Semitexa\Platform\User\Domain\Enum\UserRole;
use Semitexa\Platform\User\Domain\Model\PlatformUser;
use Semitexa\Platform\User\Domain\Model\UserAct;
use Semitexa\Ssr\Application\Service\I18n\Translator;
use Semitexa\Testing\Traits\BuildsContainerManagedObjects;

/** An application asks to work as a person, and their answer goes back to it (id-mcp-oauth-for-cloud-connectors). */
final class OsAgentConnectionTest extends TestCase
{
    use BuildsContainerManagedObjects;

    private const string ISSUER = 'https://clinic.example';
    private const string CLAUDE = 'https://claude.ai/api/mcp/auth_callback';
    private const string KNOWN = '0193e9a0-0000-7000-8000-000000000001';
    private const string UNKNOWN = '0193e9a0-0000-7000-8000-000000000002';
    private const string ROOTS = '0193e9a0-0000-7000-8000-000000000003';
    private const string ANNA = '01900000-0000-7000-8000-000000000002';

    // RFC 7636 Appendix B.
    private const string VERIFIER = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';
    private const string CHALLENGE = 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM';

    private OrmManager $orm;
    private OAuthAuthorizationCodes $codes;
    private OsAgentConnection $agents;
    private SessionInterface $session;
    private \DateTimeImmutable $now;

    /** The site that is asked; the app's root one when empty. */
    private string $site = 'clinic';

    protected function setUp(): void
    {
        $this->orm = new OrmManager(config: new ConnectionConfig(driver: 'sqlite', sqliteMemory: true));
        $this->orm->getAdapter()->execute('CREATE TABLE api_oauth_clients (id BLOB PRIMARY KEY, tenant_id VARCHAR(64) NOT NULL, client_name VARCHAR(255) NULL,
            redirect_uris_json TEXT NOT NULL, created_at DATETIME NOT NULL, last_used_at DATETIME NULL)');
        $this->orm->getAdapter()->execute('CREATE TABLE api_oauth_codes (id BLOB PRIMARY KEY, code_hash VARCHAR(64) NOT NULL UNIQUE, tenant_id VARCHAR(64) NOT NULL,
            client_id VARCHAR(36) NOT NULL, account_id VARCHAR(64) NOT NULL, redirect_uri VARCHAR(2000) NOT NULL, code_challenge VARCHAR(128) NOT NULL,
            resource VARCHAR(2000) NOT NULL, scope VARCHAR(255) NOT NULL, expires_at DATETIME NOT NULL, created_at DATETIME NOT NULL, redeemed_at DATETIME NULL)');
        $clients = $this->createWithDependencies(OAuthClientRepository::class, ['orm' => $this->orm]);
        $this->codes = $this->createWithDependencies(OAuthAuthorizationCodes::class, [
            'codes' => $this->createWithDependencies(OAuthAuthorizationCodeRepository::class, ['orm' => $this->orm]), 'clients' => $clients,
        ]);
        $site = new class(fn (): string => $this->site) implements TenantContextStoreInterface {
            /** @param \Closure(): string $id */
            public function __construct(private readonly \Closure $id) {}
            public function get(): TenantContextInterface { return $this->tryGet(); }
            public function tryGet(): TenantContextInterface
            {
                $context = new DefaultTenantContext();
                if (($this->id)() !== '') {
                    $context->setLayers(new OrganizationValue(($this->id)()));
                }

                return $context;
            }
            public function set(TenantContextInterface $context): void {}
            public function clear(): void {}
        };
        $this->agents = $this->createWithDependencies(OsAgentConnection::class, [
            'validator' => $this->createWithDependencies(OAuthAuthorizeRequestValidator::class, ['clients' => $clients]),
            'codes' => $this->codes,
            'tokens' => $this->createWithDependencies(OsPersonalTokens::class, [
                'issuer' => new MachineCredentialIssuer(), 'store' => new MachineCredentialRepository(), 'endpointInstalled' => true,
            ]),
            'tenants' => $site,
        ]);
        $this->session = new class implements SessionInterface {
            /** @var array<class-string, object> */
            private array $segments = [];

            public function getPayload(string $payloadClass): object
            {
                $segment = $this->segments[$payloadClass] ??= new $payloadClass();
                assert($segment instanceof $payloadClass);

                return $segment;
            }

            public function setPayload(object $payload): void { $this->segments[$payload::class] = $payload; }
            public function regenerate(): void {}
            public function get(string $key, mixed $default = null): mixed { return $default; }
            public function set(string $key, mixed $value): void {}
            public function has(string $key): bool { return false; }
            public function remove(string $key): void {}
            public function flash(string $key, mixed $value): void {}
            public function getFlash(string $key, mixed $default = null): mixed { return $default; }
            public function clear(): void { $this->segments = []; }
            public function save(): void {}
            public function getId(): string { return 's'; }
        };
        $this->now = new \DateTimeImmutable('2026-12-23 10:00:00');
        $clients->save(new OAuthClient(self::KNOWN, 'clinic', 'Claude', [self::CLAUDE], $this->now));
        $clients->save(new OAuthClient(self::UNKNOWN, 'clinic', 'Claude', ['https://elsewhere.example/cb?from=x'], $this->now));
    }

    protected function tearDown(): void
    {
        $this->orm->shutdown();
    }

    #[Test]
    public function the_code_is_for_the_person_who_said_yes(): void
    {
        self::assertNull($this->ask(), 'nothing is sent to the application before the person answers');
        $dialog = $this->dialog();
        self::assertSame(
            ['refusal' => '', 'client' => 'Claude', 'verified' => true, 'goesTo' => 'claude.ai', 'account' => 'anna@clinic.test', 'whyNot' => null, 'another' => false, 'back' => null, 'told' => true],
            array_diff_key($dialog, ['id' => 0]),
        );

        $back = self::returned($this->answer($dialog, true), self::CLAUDE);

        self::assertSame(['code', 'state', 'iss'], array_keys($back));
        self::assertSame('a b&c', $back['state']);
        self::assertSame(self::ISSUER, $back['iss']);
        $grant = $this->codes->redeem($back['code'], self::KNOWN, self::CLAUDE, self::ISSUER . '/mcp', self::VERIFIER, 'clinic', $this->now);
        self::assertSame(self::ANNA, $grant->getAccountId());
        self::assertNull($this->agents->dialog($this->session, self::ISSUER, $this->anna(), $this->now), 'asked once');
        self::assertNull($this->answer($dialog, true), 'the button pressed twice makes one code');
        self::assertSame(1, $this->issued());
    }

    #[Test]
    public function a_no_is_told_to_the_application(): void
    {
        $this->ask();
        $back = self::returned($this->answer($this->dialog(), false), self::CLAUDE);

        self::assertSame('access_denied', $back['error']);
        self::assertSame('a b&c', $back['state']);
        self::assertSame(self::ISSUER, $back['iss']);
        self::assertSame(0, $this->issued());
    }

    /** The code of a yes that was on its way when the password was reset, and all codes were ended, is told to nobody. */
    #[Test]
    public function a_yes_given_with_a_password_that_is_no_more_gives_no_code_away(): void
    {
        $tokens = (new \ReflectionProperty($this->agents, 'tokens'))->getValue($this->agents);
        self::assertInstanceOf(OsPersonalTokens::class, $tokens);
        $users = $this->createStub(PlatformUserRepositoryInterface::class);
        $user = $this->anna()->user;
        $users->method('findById')->willReturnOnConsecutiveCalls($user, $user->withPasswordHash('y'), $user->withPasswordHash('y'));
        (new \ReflectionProperty($tokens, 'users'))->setValue($tokens, $users);

        $this->ask();
        self::assertArrayHasKey('code', self::returned($this->answer($this->dialog(), true), self::CLAUDE), 'the account is as it was');

        $this->ask();
        $back = self::returned($this->answer($this->dialog(), true), self::CLAUDE);
        self::assertSame(['error', 'error_description', 'state', 'iss'], array_keys($back));
        self::assertSame(['access_denied', 'The password or the account was changed while you answered. Start the connection again in the application.'], [$back['error'], $back['error_description']]);

        $this->ask(['client_id' => self::UNKNOWN, 'redirect_uri' => 'https://elsewhere.example/cb?from=x']);
        self::assertNull($this->answer($this->dialog(), true), 'an application nobody knows is not told at all');
        self::assertStringStartsWith('The password or the account was changed', $this->refusal(), 'the person is');
    }

    /** The request waits no more by then and nobody got its code, so the application hears that it failed here. */
    #[Test]
    public function a_yes_that_cannot_be_carried_out_is_told_as_a_failure(): void
    {
        $tokens = (new \ReflectionProperty($this->agents, 'tokens'))->getValue($this->agents);
        self::assertInstanceOf(OsPersonalTokens::class, $tokens);
        $users = $this->createStub(PlatformUserRepositoryInterface::class);
        $users->method('findById')->willThrowException(new \PDOException('the server has gone away'));
        (new \ReflectionProperty($tokens, 'users'))->setValue($tokens, $users);

        $this->ask();
        $back = self::returned($this->answer($this->dialog(), true), self::CLAUDE);
        self::assertSame(['error', 'error_description', 'state', 'iss'], array_keys($back));
        self::assertSame('server_error', $back['error']);

        $this->ask(['client_id' => self::UNKNOWN, 'redirect_uri' => 'https://elsewhere.example/cb?from=x']);
        self::assertNull($this->answer($this->dialog(), true));
        self::assertStringStartsWith('The connection could not be made', $this->refusal(), 'an application nobody knows is not told, the person is');
    }

    #[Test]
    public function a_code_that_cannot_be_stored_is_told_as_a_failure_too(): void
    {
        $this->ask();
        $dialog = $this->dialog();
        $this->orm->getAdapter()->execute('DROP TABLE api_oauth_codes');

        self::assertSame('server_error', self::returned($this->answer($dialog, true), self::CLAUDE)['error']);
    }

    /** Between the check of the request and its code: the address of an application the site no longer has is no place to send anyone. */
    #[Test]
    public function an_application_removed_meanwhile_is_not_answered(): void
    {
        $this->ask();
        $dialog = $this->dialog();
        $clients = $this->createStub(OAuthClientRepositoryInterface::class);
        $clients->method('atomically')->willReturnCallback(static fn (callable $work): mixed => $work());
        (new \ReflectionProperty($this->codes, 'clients'))->setValue($this->codes, $clients);

        self::assertNull($this->answer($dialog, true));
        self::assertStringContainsString('not registered', $this->refusal());
        self::assertSame(0, $this->issued());
    }

    /** @return iterable<string, array{UserPrincipal|null, string, bool}> who, what they read, and whether another account would help */
    public static function whoCannot(): iterable
    {
        $user = static fn (string $site, bool $issued = false): PlatformUser => new PlatformUser(id: self::ANNA, email: 'anna@clinic.test', passwordHash: 'x', displayName: 'Anna', tenantId: $site, role: UserRole::Member, passwordIssuedByOperator: $issued);
        $act = new UserAct('a', 'boss', self::ANNA, 'clinic', 'x', new \DateTimeImmutable(), new \DateTimeImmutable('+1 hour'));
        yield 'nobody' => [null, 'no account', false];
        yield 'an owner acting as the user' => [new UserPrincipal($user('clinic'), $act), 'only they can connect', false];
        yield 'a password the operator chose' => [new UserPrincipal($user('clinic', true)), 'your own password', false];
        yield 'an owner of no site' => [new UserPrincipal($user('')), 'belongs to this site', true];
        yield 'an account of another site' => [new UserPrincipal($user('shop')), 'belongs to this site', true];
    }

    /**
     * The dialog says why and is over: held open, it kept them from the Settings it sent them to. Where another account
     * would help it waits for that instead, and has no link past the server. A yes sent past it is no yes.
     */
    #[Test]
    #[DataProvider('whoCannot')]
    public function whoever_cannot_let_it_in_is_told_why_and_no_code_is_made(?UserPrincipal $who, string $why, bool $another): void
    {
        $this->ask();
        $dialog = $this->agents->dialog($this->session, self::ISSUER, $who, $this->now);
        self::assertIsArray($dialog);
        self::assertStringContainsString($why, $dialog['whyNot'] ?? '');

        self::assertSame([$another, $who?->user->getEmail() ?? ''], [$dialog['another'] ?? null, $dialog['account'] ?? null]);
        if ($another) {
            self::assertNull($dialog['back'] ?? null, 'the way back ends the request, and a link ends nothing');
            self::assertEquals($dialog, $this->agents->dialog($this->session, self::ISSUER, $who, $this->now), 'said until they choose');
        } else {
            self::assertSame('access_denied', self::returned($dialog['back'] ?? null, self::CLAUDE)['error']);
            self::assertNull($this->agents->dialog($this->session, self::ISSUER, $who, $this->now), 'said once');
        }
        $id = $dialog['id'] ?? '';
        self::assertNotSame('', $id);
        $this->ask();
        self::assertNull($this->agents->forAnotherAccount($this->session, self::ISSUER, $who, $id, $this->now), 'a request that came since is another one');
        $id = $this->session->getPayload(OsAgentRequestSegment::class)->getId();
        self::assertSame($another, $this->agents->forAnotherAccount($this->session, self::ISSUER, $who, $id, $this->now) !== null, 'nobody is signed out for nothing');

        $this->ask();
        $id = $this->session->getPayload(OsAgentRequestSegment::class)->getId();
        $back = self::returned($this->agents->answer($this->session, self::ISSUER, $who, $id, true, $this->now), self::CLAUDE);

        self::assertSame('access_denied', $back['error']);
        self::assertSame(0, $this->issued());
    }

    /** An application may register on any site of the app, and /mcp may be on for another one only (MCP_ENDPOINT). */
    #[Test]
    public function a_site_without_the_endpoint_says_that_it_connects_none(): void
    {
        $tokens = (new \ReflectionProperty($this->agents, 'tokens'))->getValue($this->agents);
        self::assertInstanceOf(OsPersonalTokens::class, $tokens);
        (new \ReflectionProperty($tokens, 'endpointInstalled'))->setValue($tokens, false);
        $this->ask();
        $dialog = $this->agents->dialog($this->session, self::ISSUER, $this->anna(), $this->now);

        self::assertSame('Connecting applications is turned off on this site.', $dialog['whyNot'] ?? null);
        self::assertSame(['access_denied', 0], [self::returned($dialog['back'] ?? null, self::CLAUDE)['error'], $this->issued()]);

        // Nor does it send anyone away for another account, or to Settings for another password: neither would help.
        foreach (['an account of another site', 'a password the operator chose'] as $who) {
            $this->ask();
            $dialog = $this->agents->dialog($this->session, self::ISSUER, iterator_to_array(self::whoCannot())[$who][0], $this->now) ?? [];
            self::assertSame(['Connecting applications is turned off on this site.', false], [$dialog['whyNot'] ?? null, $dialog['another'] ?? null], $who);
        }

        // Anyone may send a person here for an application of their own: this page leads to no site of theirs.
        $this->ask(['client_id' => self::UNKNOWN, 'redirect_uri' => 'https://elsewhere.example/cb?from=x']);
        $dialog = $this->agents->dialog($this->session, self::ISSUER, $this->anna(), $this->now) ?? [];
        self::assertSame('Connecting applications is turned off on this site.', $dialog['whyNot'] ?? null);
        self::assertArrayHasKey('back', $dialog);
        self::assertNull($dialog['back']);
    }

    /** The protocol lets an application be told in ASCII only (RFC 6749 §4.1.2.1); the person reads their own language. */
    #[Test]
    public function the_person_is_told_in_their_language_and_the_application_in_plain_english(): void
    {
        $read = static function (string $language): array {
            /** @var array<string, string> $pack */
            $pack = json_decode((string) file_get_contents(\dirname(__DIR__, 3) . "/src/Application/View/locales/{$language}.json"), true);

            return $pack;
        };
        $toApplications = array_filter($read('en'), static fn (string $key): bool => str_starts_with($key, 'agent.why-not.') || $key === 'agent.refused.failed', ARRAY_FILTER_USE_KEY);
        self::assertCount(8, $toApplications);
        self::assertSame($toApplications, preg_grep('/^[\x20\x21\x23-\x5B\x5D-\x7E]+$/', $toApplications));

        $tokens = (new \ReflectionProperty($this->agents, 'tokens'))->getValue($this->agents);
        self::assertInstanceOf(OsPersonalTokens::class, $tokens);
        (new \ReflectionProperty($tokens, 'endpointInstalled'))->setValue($tokens, false);
        [$before, $locale] = [(new \ReflectionClass(Translator::class))->getStaticProperties(), LocaleContextStore::getLocale()];
        Translator::setPackageLocaleDirs([]);
        Translator::reset();
        try {
            Translator::getCatalog()->addMessages('uk', 'os', $read('uk'));
            $words = new OsWords('uk');

            $this->ask();
            $dialog = $this->agents->dialog($this->session, self::ISSUER, $this->anna(), $this->now, $words);
            self::assertSame('На цьому сайті підключення застосунків вимкнено.', $dialog['whyNot'] ?? null);
            self::assertSame('Connecting applications is turned off on this site.', self::returned($dialog['back'] ?? null, self::CLAUDE)['error_description']);

            $this->ask(['client_id' => self::UNKNOWN, 'redirect_uri' => 'https://elsewhere.example/cb?from=x', 'code_challenge_method' => 'plain']);
            self::assertSame(
                ['refusal' => 'Сайт не прийняв запит застосунку. Його розробникові допоможе ця причина: PKCE with code_challenge_method S256 is required.'],
                $this->agents->dialog($this->session, self::ISSUER, $this->anna(), $this->now, $words),
            );

            // Gone while the request waited: before it was shown, and between the question and the answer.
            $gone = 'Сайт не прийняв запит застосунку. Його розробникові допоможе ця причина: This application is not registered on this site.';
            $this->ask(['client_id' => self::UNKNOWN, 'redirect_uri' => 'https://elsewhere.example/cb?from=x']);
            $asked = $this->session->getPayload(OsAgentRequestSegment::class);
            $this->orm->getAdapter()->execute('DELETE FROM api_oauth_clients');
            self::assertSame(['refusal' => $gone], $this->agents->dialog($this->session, self::ISSUER, $this->anna(), $this->now, $words));
            $this->session->setPayload($asked);
            self::assertNull($this->agents->answer($this->session, self::ISSUER, $this->anna(), $asked->getId(), true, $this->now));
            self::assertSame(['refusal' => $gone], $this->agents->dialog($this->session, self::ISSUER, $this->anna(), $this->now, $words));
        } finally {
            Translator::reset();
            foreach ($before as $property => $value) {
                (new \ReflectionProperty(Translator::class, $property))->setValue(null, $value);
            }
            LocaleContextStore::setLocale($locale); // Translator::reset() made it English
        }
    }

    /** Anyone may register an application: a link to a broken request must not carry a browser off to its address. */
    #[Test]
    public function a_broken_request_is_sent_back_to_a_known_connector_only(): void
    {
        $back = self::returned($this->ask(['code_challenge_method' => 'plain']), self::CLAUDE);
        self::assertSame('invalid_request', $back['error']);
        self::assertNull($this->agents->dialog($this->session, self::ISSUER, $this->anna(), $this->now));

        self::assertNull($this->ask(['client_id' => self::UNKNOWN, 'redirect_uri' => 'https://elsewhere.example/cb?from=x', 'code_challenge_method' => 'plain']));
        self::assertSame(['refusal' => 'PKCE with code_challenge_method S256 is required.'], $this->agents->dialog($this->session, self::ISSUER, $this->anna(), $this->now));
        self::assertNull($this->agents->dialog($this->session, self::ISSUER, $this->anna(), $this->now), 'said once');

        self::assertNull($this->ask(['redirect_uri' => 'https://evil.example/cb']));
        self::assertStringContainsString('not one it registered', $this->agents->dialog($this->session, self::ISSUER, $this->anna(), $this->now)['refusal'] ?? '');
    }

    /** @return iterable<string, array{string}> */
    public static function twice(): iterable
    {
        yield 'a scalar' => ['response_type=token&' . self::query()];
        yield 'as a list' => [self::query() . '&state[]=other'];
        yield 'encoded' => [self::query() . '&%63lient_id=' . self::UNKNOWN];
        yield 'the same value' => [self::query() . '&scope=mcp'];
    }

    /** Parsed, only the last of the two was seen, and the request was taken. */
    #[Test]
    #[DataProvider('twice')]
    public function a_parameter_sent_twice_is_refused(string $query): void
    {
        self::assertNull($this->agents->ask($this->session, self::ISSUER, $query, $this->now));

        self::assertSame(['refusal' => 'The application sent a parameter of its request twice.'], $this->agents->dialog($this->session, self::ISSUER, $this->anna(), $this->now));
    }

    /** As the server hands it over: the parameters parsed, the address without them. */
    #[Test]
    public function the_route_reads_the_query_as_it_was_sent(): void
    {
        self::onTheSite(function (): void {
            foreach (['response_type=token&' . self::query() => 'twice', self::query() => ''] as $sent => $said) {
                parse_str($sent, $parsed);
                $request = new Request('GET', '/oauth/authorize', ['Host' => 'clinic.example'], $parsed, [], ['query_string' => $sent], []);
                $handler = $this->createWithDependencies(AgentAskHandler::class, ['session' => $this->session, 'request' => $request, 'agents' => $this->agents, 'policy' => new OsAuthPolicy()]);

                self::assertSame('/os', $handler->handle(new AgentAskPayload(), new ResourceResponse())->getRedirectUrl());

                $refusal = ($this->agents->dialog($this->session, self::ISSUER, $this->anna(), new \DateTimeImmutable()) ?? self::fail('nothing is asked'))['refusal'];
                self::assertSame($said !== '', str_contains($refusal, 'twice'));
            }
        });
    }

    /** The route takes the answer for the site of the store the project binds, as it took the request. */
    #[Test]
    public function the_route_sends_the_answer_from_the_site_that_was_asked(): void
    {
        self::assertSame('/os', $this->asksFor(['state' => 'x1']));
        $dialog = $this->agents->dialog($this->session, self::ISSUER, $this->anna(), new \DateTimeImmutable()) ?? self::fail('nothing is asked');
        $payload = new AgentAnswerPayload();
        $payload->setAsked($dialog['id'] ?? self::fail($dialog['refusal']));
        $payload->setAnswer('deny');

        $url = self::onTheSite(function () use ($payload): ?string {
            $request = new Request('POST', AgentAnswerPayload::PATH, ['Host' => 'clinic.example'], [], [], [], []);
            $handler = $this->createWithDependencies(AgentAnswerHandler::class, [
                'session' => $this->session, 'request' => $request, 'agents' => $this->agents, 'policy' => new OsAuthPolicy(),
                'admins' => $this->createWithDependencies(OsAdminSession::class),
            ]);

            return $this->address($handler->handle($payload, new ResourceResponse()));
        });

        $given = self::returned($url, self::CLAUDE);
        self::assertSame(['access_denied', 'x1', self::ISSUER], [$given['error'] ?? null, $given['state'] ?? null, $given['iss'] ?? null]);
    }

    /** The desktop shows the question of the site the store names, and no other page may frame its button. */
    #[Test]
    public function the_desktop_asks_on_the_site_that_was_asked(): void
    {
        self::assertSame('/os', $this->asksFor([]));
        $settings = $this->createStub(SettingsStoreInterface::class);
        [$own, $site] = [new OsAuthPolicy(), new OsAuthPolicy()];
        (new \ReflectionProperty($own, 'windowMode'))->setValue($own, WindowMode::Os);
        $handler = $this->createWithDependencies(OsShellHandler::class, [
            'session' => $this->session, 'agents' => $this->agents, 'authPolicy' => $own,
            'request' => new Request('GET', '/os', ['Host' => 'clinic.example'], [], [], [], []),
            'admins' => $this->createWithDependencies(OsAdminSession::class),
            'prefs' => $this->createWithDependencies(OsPreferences::class, ['settings' => $settings]),
            'inputLayouts' => $this->createWithDependencies(InputLayoutStore::class, ['settings' => $settings]),
            // Nobody is signed in: no skills, whose manifest would take the whole project.
            'skillScope' => $this->createWithDependencies(OsSkillScope::class, ['policy' => $site]),
            'windowMode' => WindowMode::Web, 'bridgeUrl' => '',
        ]);
        $before = getenv('SEMITEXA_OS_ASSISTANT');
        putenv('SEMITEXA_OS_ASSISTANT=off');
        try {
            $shell = self::onTheSite(static fn (): OsShellResource => $handler->handle(new OsShellPayload(), new OsShellResource()));
        } finally {
            putenv($before === false ? 'SEMITEXA_OS_ASSISTANT' : 'SEMITEXA_OS_ASSISTANT=' . $before);
        }

        $asked = $shell->getRenderContext()['agentRequest'] ?? null;
        self::assertIsArray($asked, 'nothing is asked');
        self::assertSame(['', 'Claude', 'claude.ai'], [$asked['refusal'] ?? null, $asked['client'] ?? null, $asked['goesTo'] ?? null]);
        self::assertSame('DENY', $shell->getHeaders()['X-Frame-Options'] ?? null);
        self::assertSame('no-store', $shell->getHeaders()['Cache-Control'] ?? null, 'Back brings one person\'s desktop to nobody else');
    }

    /** Whoever asks it reads the site from the store: nothing but this service asks the framework's class. */
    #[Test]
    public function the_site_is_asked_of_one_place(): void
    {
        $asking = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 3) . '/src', \FilesystemIterator::SKIP_DOTS)) as $file) {
            assert($file instanceof \SplFileInfo);
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $source = file_get_contents($file->getPathname());
            self::assertNotFalse($source, $file->getPathname());
            if (str_contains($source, 'OAuthIssuer::for(')) {
                $asking[] = $file->getFilename();
            }
        }

        self::assertSame(['OsAgentConnection.php'], $asking);
    }

    /** It took the known one's name: the dialog says it is not known, and where the answer goes. */
    #[Test]
    public function an_unknown_application_is_shown_as_one_and_answered_at_its_own_address(): void
    {
        $this->ask(['client_id' => self::UNKNOWN, 'redirect_uri' => 'https://elsewhere.example/cb?from=x', 'state' => null]);
        $dialog = $this->dialog();
        self::assertFalse($dialog['verified'] ?? null);
        self::assertSame('elsewhere.example', $dialog['goesTo'] ?? null);

        $url = (string) $this->answer($dialog, true);

        self::assertMatchesRegularExpression('#^https://elsewhere\.example/cb\?from=x&code=[\w-]{43}&iss=https%3A%2F%2Fclinic\.example$#', $url);
    }

    #[Test]
    public function an_answer_to_an_earlier_request_does_not_answer_the_one_that_came_since(): void
    {
        $this->ask();
        $first = $this->dialog();
        $this->ask(['client_id' => self::UNKNOWN, 'redirect_uri' => 'https://elsewhere.example/cb?from=x']);

        self::assertNull($this->answer($first, true));

        self::assertSame(0, $this->issued());
        self::assertSame('elsewhere.example', $this->dialog()['goesTo'] ?? null, 'the later one is still asked about');
    }

    /** The browser was sent to `/`: a redirect keeps a visitor on this site, and the application waited for an answer that never came. */
    #[Test]
    public function the_browser_gets_back_to_the_application(): void
    {
        foreach (['code' => true, 'error' => false] as $given => $allowed) {
            $this->ask();
            $address = $this->address(OsAgentRedirect::send(new ResourceResponse(), $this->answer($this->dialog(), $allowed), '/os'));
            self::assertArrayHasKey($given, self::returned($address, self::CLAUDE));
        }

        self::assertSame('/os', $this->address(OsAgentRedirect::send(new ResourceResponse(), null, '/os')), 'nothing to answer: the desktop says so');
    }

    /** What a connector whose address is known is told at once, by the route that takes its request. */
    #[Test]
    public function a_known_connector_is_told_at_its_own_address(): void
    {
        self::assertSame('invalid_scope', self::returned($this->asksFor(['scope' => 'everything']), self::CLAUDE)['error'] ?? null);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function addressesNobodyAgreedTo(): iterable
    {
        foreach (['https://evil.example/', self::CLAUDE . '/', self::CLAUDE . '?next=https://evil.example', self::CLAUDE . '#x', 'https://claude.ai/',
            'https://CLAUDE.ai/api/mcp/auth_callback', 'http://claude.ai/api/mcp/auth_callback', 'https://claude.ai:444/api/mcp/auth_callback',
            'https://claude.ai@evil.example/api/mcp/auth_callback', 'https://claude.ai.evil.example/api/mcp/auth_callback',
            self::CLAUDE . "\r\nLocation: https://evil.example/", '//evil.example/', 'javascript:alert(1)'] as $address) {
            yield 'not registered: ' . rawurlencode($address) => [['redirect_uri' => $address, 'scope' => 'everything']];
        }
        // Registered by whoever wrote the link, and no person has said yes to it.
        yield 'an unknown application' => [['client_id' => self::UNKNOWN, 'redirect_uri' => 'https://elsewhere.example/cb?from=x', 'scope' => 'everything']];
        yield 'an application that is not there' => [['client_id' => '0193e9a0-0000-7000-8000-000000000009']];
        yield 'an address of another application' => [['redirect_uri' => 'https://elsewhere.example/cb?from=x']];
    }

    /**
     * Only an address the application registered, the whole of it, ever leaves the site.
     *
     * @param array<string, mixed> $change
     */
    #[Test]
    #[DataProvider('addressesNobodyAgreedTo')]
    public function no_link_sends_the_browser_anywhere_else(array $change): void
    {
        self::assertSame('/os', $this->asksFor($change));
        self::assertNotSame('', $this->agents->dialog($this->session, self::ISSUER, $this->anna(), new \DateTimeImmutable())['refusal'] ?? '');
        self::assertSame(0, $this->issued());
    }

    /** Anyone may register an application here: refusing one does not take the person to its site. */
    #[Test]
    public function a_refused_application_nobody_knows_does_not_get_the_browser(): void
    {
        $this->ask(['client_id' => self::UNKNOWN, 'redirect_uri' => 'https://elsewhere.example/cb?from=x']);
        self::assertSame('/os', $this->address(OsAgentRedirect::send(new ResourceResponse(), $this->answer($this->dialog(), false), '/os')));
        self::assertNull($this->agents->dialog($this->session, self::ISSUER, $this->anna(), $this->now), 'and it is not asked about again');

        // Said yes to, it gets its answer at the whole address it registered, its own parameter kept.
        $this->ask(['client_id' => self::UNKNOWN, 'redirect_uri' => 'https://elsewhere.example/cb?from=x', 'state' => "a\r\nLocation: https://evil.example/"]);
        $address = (string) $this->address(OsAgentRedirect::send(new ResourceResponse(), $this->answer($this->dialog(), true), '/os'));
        self::assertStringStartsWith('https://elsewhere.example/cb?from=x&code=', $address);
        self::assertStringContainsString('&state=a%0D%0ALocation%3A%20https%3A%2F%2Fevil.example%2F&', $address, 'what it sent goes back as a value');
        self::assertDoesNotMatchRegularExpression('/[\x00-\x20]/', $address);
    }

    /** A program on the person's own computer listens on a port it takes when it starts (RFC 8252 §7.3). */
    #[Test]
    public function a_program_on_this_computer_is_told_either_way(): void
    {
        $this->orm->getAdapter()->execute("UPDATE api_oauth_clients SET redirect_uris_json = '[\"http://localhost/callback\"]'");
        foreach (['code' => true, 'error' => false] as $given => $allowed) {
            $this->ask(['redirect_uri' => 'http://localhost:51234/callback']);
            self::assertArrayHasKey($given, self::returned($this->address(OsAgentRedirect::send(new ResourceResponse(), $this->answer($this->dialog(), $allowed), '/os')), 'http://localhost:51234/callback'));
        }
    }

    /** The application was taken away while the person was reading: their yes has nowhere to go. */
    #[Test]
    public function an_address_that_is_no_longer_registered_gets_no_answer(): void
    {
        $this->ask();
        $dialog = $this->dialog();
        $this->orm->getAdapter()->execute("UPDATE api_oauth_clients SET redirect_uris_json = '[\"https://elsewhere.example/cb\"]'");

        self::assertSame('/os', $this->address(OsAgentRedirect::send(new ResourceResponse(), $this->answer($dialog, true), '/os')));
        self::assertSame(0, $this->issued());
    }

    /** Whoever signed in next was asked about it, and their yes let the other person's application in as them. */
    #[Test]
    public function signing_out_ends_the_request(): void
    {
        $this->ask();
        self::assertSame('Claude', $this->dialog()['client'] ?? null);

        (new OsAdminSession())->signOut($this->session);

        self::assertNull($this->agents->dialog($this->session, self::ISSUER, $this->anna(), $this->now));
    }

    /** The owner of the app is signed in, and the application is for the clinic's own account. */
    #[Test]
    public function the_person_signs_in_with_another_account_and_the_same_request_goes_on(): void
    {
        [$boss, $admins] = $this->consoleOf(new PlatformUser(id: '01900000-0000-7000-8000-000000000001', email: 'boss@cloud.test', passwordHash: 'x', displayName: 'Boss', role: UserRole::Owner));
        $admins->signIn($this->session, $boss);
        $this->asksFor(['state' => 'x1']);
        $asked = $this->session->getPayload(OsAgentRequestSegment::class);
        $asked->setAskedAt($asked->getAskedAt() - 300);
        $this->session->setPayload($asked);
        $before = clone $asked;
        $shown = $this->agents->dialog($this->session, self::ISSUER, $admins->principalHere($this->session), new \DateTimeImmutable());
        self::assertSame(['boss@cloud.test', true], [$shown['account'] ?? null, $shown['another'] ?? null]);

        self::assertSame('/os', $this->chooses($admins, 'another request', AgentAnswerPayload::SWITCH), 'not the one asked about');
        self::assertSame('boss@cloud.test', $admins->currentHere($this->session)?->getEmail(), 'and nobody is signed out for it');

        self::assertSame('/os/login', $this->chooses($admins, $before->getId(), AgentAnswerPayload::SWITCH));
        self::assertNull($admins->current($this->session));
        self::assertSame('/os', $admins->takeIntendedPath($this->session), 'the desktop is next, where it is asked again');
        $after = $this->session->getPayload(OsAgentRequestSegment::class);
        self::assertSame([$before->getQuery(), $before->getAskedAt()], [$after->getQuery(), $after->getAskedAt()], 'its time goes on');
        self::assertNotSame($before->getId(), $after->getId());

        $now = new \DateTimeImmutable();
        self::assertNull($this->agents->answer($this->session, self::ISSUER, $this->anna(), $before->getId(), true, $now), 'a tab of the account before answers nothing');
        self::assertSame(0, $this->issued(), 'nor is the switch itself a yes');
        $asked = $this->agents->dialog($this->session, self::ISSUER, $this->anna(), $now) ?? [];
        self::assertSame(['Claude', 'anna@clinic.test', null, false], [$asked['client'] ?? null, $asked['account'] ?? null, $asked['whyNot'] ?? null, $asked['another'] ?? null]);
        $given = self::returned($this->agents->answer($this->session, self::ISSUER, $this->anna(), $after->getId(), true, $now), self::CLAUDE);
        self::assertSame(['x1', [self::ANNA]], [$given['state'] ?? null, array_column($this->orm->getAdapter()->execute('SELECT account_id FROM api_oauth_codes')->rows, 'account_id')]);
    }

    /**
     * Review: with SESSION_COOKIE_DOMAIN one session is of every site. An owner who acts as a user of the shop is
     * themselves at the clinic, and a sign-out ends an act under way and only that: /os/login sent them straight back.
     */
    #[Test]
    public function an_owner_who_acts_on_another_site_is_signed_out_too(): void
    {
        $users = [
            'boss' => new PlatformUser(id: 'boss', email: 'boss@cloud.test', passwordHash: 'x', displayName: 'Boss', role: UserRole::Owner),
            'olha' => new PlatformUser(id: 'olha', email: 'olha@shop.test', passwordHash: 'x', displayName: 'Olha', tenantId: 'shop', role: UserRole::Member),
        ];
        $all = $this->createStub(PlatformUserRepositoryInterface::class);
        $all->method('findById')->willReturnCallback(static fn (string $id): ?PlatformUser => $users[$id] ?? null);
        foreach ([
            'CREATE TABLE platform_user_sign_in (handle_hash CHAR(64) PRIMARY KEY, user_id VARCHAR(36), credential_version INT, ended_at DATETIME)',
            'CREATE TABLE platform_user_act (id CHAR(32) PRIMARY KEY, secret_hash CHAR(64), actor_id VARCHAR(36), actor_sign_in CHAR(64), actor_credential_version INT, target_id VARCHAR(36),
                tenant_id VARCHAR(64), reason VARCHAR(500), started_at DATETIME, ends_at DATETIME, accepted_at DATETIME, ended_at DATETIME, ended_reason VARCHAR(32))',
            "INSERT INTO platform_user_sign_in VALUES ('s', 'boss', 0, NULL)",
            "INSERT INTO platform_user_act VALUES ('a', '" . hash('sha256', 'handle') . "', 'boss', 's', 0, 'olha', 'shop', 'Help', '2026-12-23 10:00:00', '2099-01-01 00:00:00', '2026-12-23 10:00:00', NULL, NULL)",
        ] as $sql) {
            $this->orm->getAdapter()->execute($sql);
        }
        $acts = $this->createWithDependencies(ActingAsUser::class, ['orm' => $this->orm, 'users' => $all, 'journal' => $this->createWithDependencies(SecurityJournal::class, ['orm' => $this->orm])]);
        [, $admins] = $this->consoleOf($users['boss'], $acts);
        $admins->signIn($this->session, $users['boss']);
        $admins->actUnder($this->session, 'handle');
        self::assertSame('boss', $admins->principalHere($this->session)?->user->getId(), 'themselves here');
        $this->asksFor([]);

        self::assertSame('/os/login', $this->chooses($admins, $this->session->getPayload(OsAgentRequestSegment::class)->getId(), AgentAnswerPayload::SWITCH));

        self::assertNull($admins->current($this->session), 'nobody is signed in: the sign-in page has a form');
        self::assertNotSame('', $this->session->getPayload(OsAgentRequestSegment::class)->getQuery());
        self::assertSame([['ended_reason' => ActingAsUser::ENDED_BY_ACTOR]], array_map(static fn (array $row): array => ['ended_reason' => $row['ended_reason']], $this->orm->getAdapter()->execute('SELECT ended_reason FROM platform_user_act')->rows));
    }

    /** The switch signed them out, and the sign-in page of a browser that needs none sent them back: signed out, and the request gone. */
    #[Test]
    public function no_other_account_is_offered_where_nobody_is_asked_to_sign_in(): void
    {
        [$boss, $admins] = $this->consoleOf(new PlatformUser(id: '01900000-0000-7000-8000-000000000001', email: 'boss@cloud.test', passwordHash: 'x', displayName: 'Boss', role: UserRole::Owner));
        $admins->signIn($this->session, $boss);
        $policy = new OsAuthPolicy();
        (new \ReflectionProperty($this->agents, 'policy'))->setValue($this->agents, $policy);
        $this->asksFor([]);
        $id = $this->session->getPayload(OsAgentRequestSegment::class)->getId();
        self::assertTrue($this->agents->dialog($this->session, self::ISSUER, $admins->currentPrincipal($this->session), new \DateTimeImmutable())['another'] ?? null);

        (new \ReflectionProperty($policy, 'windowMode'))->setValue($policy, WindowMode::Os);
        self::assertFalse($policy->isRequired());

        self::assertSame('/os', $this->chooses($admins, $id, AgentAnswerPayload::SWITCH));
        self::assertSame('boss@cloud.test', $admins->current($this->session)?->getEmail(), 'nobody is signed out');
        $dialog = $this->agents->dialog($this->session, self::ISSUER, $admins->currentPrincipal($this->session), new \DateTimeImmutable()) ?? [];
        self::assertSame([false, 'access_denied'], [$dialog['another'] ?? null, self::returned(is_string($dialog['back'] ?? null) ? $dialog['back'] : null, self::CLAUDE)['error']]);
    }

    /** Allow and Deny said it already; this button brought back an empty desktop, without a word. */
    #[Test]
    public function another_account_for_a_request_closed_in_another_tab_is_told_that_it_is_closed(): void
    {
        [$boss, $admins] = $this->consoleOf(new PlatformUser(id: '01900000-0000-7000-8000-000000000001', email: 'boss@cloud.test', passwordHash: 'x', displayName: 'Boss', role: UserRole::Owner));
        $admins->signIn($this->session, $boss);
        $this->asksFor([]);
        $id = $this->session->getPayload(OsAgentRequestSegment::class)->getId();
        $this->chooses($admins, $id, AgentAnswerPayload::CLOSE);

        self::assertSame('/os', $this->chooses($admins, $id, AgentAnswerPayload::SWITCH));

        self::assertSame('boss@cloud.test', $admins->current($this->session)?->getEmail());
        self::assertStringStartsWith('This request is no longer open.', $this->refusal());

        // One that came since is asked about, and nothing is said of the one before.
        $this->asksFor([]);
        self::assertSame('/os', $this->chooses($admins, $id, AgentAnswerPayload::SWITCH));
        self::assertSame(['', false], [$this->session->getPayload(OsAgentRequestSegment::class)->getRefusal(), $this->session->getPayload(OsAgentRequestSegment::class)->getQuery() === '']);
    }

    /** Without tenancy there is no root site to be on, and an account of another one is still not of this. */
    #[Test]
    public function without_tenancy_another_account_may_be_the_one(): void
    {
        $agents = $this->createWithDependencies(OsAgentConnection::class, array_map(
            fn (string $name): mixed => (new \ReflectionProperty($this->agents, $name))->getValue($this->agents),
            ['validator' => 'validator', 'codes' => 'codes', 'tokens' => 'tokens'],
        ));
        $clients = $this->createWithDependencies(OAuthClientRepository::class, ['orm' => $this->orm]);
        $clients->save(new OAuthClient(self::ROOTS, 'default', 'Claude', [self::CLAUDE], $this->now));
        $agents->ask($this->session, self::ISSUER, self::query(['client_id' => self::ROOTS]), $this->now);

        $dialog = $agents->dialog($this->session, self::ISSUER, $this->anna(), $this->now) ?? [];

        self::assertStringContainsString('belongs to this site', is_string($dialog['whyNot'] ?? null) ? $dialog['whyNot'] : '');
        self::assertTrue($dialog['another'] ?? null);
    }

    /** A registered application is asked about by the name it gave itself, and hears nothing that it did not ask the person for. */
    #[Test]
    public function an_application_nobody_knows_has_no_way_back_offered(): void
    {
        $this->ask(['client_id' => self::UNKNOWN, 'redirect_uri' => 'https://elsewhere.example/cb?from=x']);

        self::assertFalse($this->dialog()['told'] ?? null);
    }

    /** On the app's root site only owners sign in, and none of them is an account of a site. */
    #[Test]
    public function the_root_site_sends_nobody_to_sign_in_with_another_account(): void
    {
        $this->site = '';
        $clients = $this->createWithDependencies(OAuthClientRepository::class, ['orm' => $this->orm]);
        $clients->save(new OAuthClient(self::ROOTS, 'default', 'Claude', [self::CLAUDE], $this->now));
        $this->ask(['client_id' => self::ROOTS]);
        $boss = new UserPrincipal(new PlatformUser(id: 'b', email: 'boss@cloud.test', passwordHash: 'x', displayName: 'Boss', role: UserRole::Owner));
        $id = $this->session->getPayload(OsAgentRequestSegment::class)->getId();

        self::assertNull($this->agents->forAnotherAccount($this->session, self::ISSUER, $boss, $id, $this->now));
        $dialog = $this->agents->dialog($this->session, self::ISSUER, $boss, $this->now) ?? [];
        self::assertStringContainsString('belongs to this site', is_string($dialog['whyNot'] ?? null) ? $dialog['whyNot'] : '');
        self::assertFalse($dialog['another'] ?? null);
        self::assertSame('access_denied', self::returned(is_string($dialog['back'] ?? null) ? $dialog['back'] : null, self::CLAUDE)['error']);
    }

    /** The console is closed to them, its answer route too: the dialog must not need an answer. */
    #[Test]
    public function an_account_the_console_is_closed_to_is_told_and_has_nothing_to_answer(): void
    {
        $policy = new OsAuthPolicy();
        (new \ReflectionProperty($this->agents, 'access'))->setValue($this->agents, $this->createWithDependencies(OsConsoleAccess::class, ['policy' => $policy]));
        self::assertTrue($policy->isRequired());
        $this->ask();

        $dialog = $this->dialog();

        self::assertSame(['Your account cannot connect applications on this site.', false], [$dialog['whyNot'] ?? null, $dialog['another'] ?? null]);
        self::assertNull($this->agents->dialog($this->session, self::ISSUER, $this->anna(), $this->now), 'said once');
    }

    #[Test]
    public function the_way_back_and_the_closed_dialog_end_the_request(): void
    {
        [$boss, $admins] = $this->consoleOf(new PlatformUser(id: '01900000-0000-7000-8000-000000000001', email: 'boss@cloud.test', passwordHash: 'x', displayName: 'Boss', role: UserRole::Owner));
        $admins->signIn($this->session, $boss);
        foreach ([AgentAnswerPayload::DENY => self::CLAUDE, AgentAnswerPayload::CLOSE => '/os'] as $answer => $goesTo) {
            $this->asksFor([]);
            $went = (string) $this->chooses($admins, $this->session->getPayload(OsAgentRequestSegment::class)->getId(), $answer);

            self::assertSame($goesTo, explode('?', $went)[0]);
            if ($answer === AgentAnswerPayload::DENY) {
                self::assertStringContainsString('belongs to this site', self::returned($went, self::CLAUDE)['error_description'], 'the application hears why');
            }
            self::assertSame('', $this->session->getPayload(OsAgentRequestSegment::class)->getQuery(), $answer . ' leaves nothing for whoever signs in next');
            self::assertSame('boss@cloud.test', $admins->current($this->session)?->getEmail());
        }
        self::assertSame(0, $this->issued());

        // Closed in an old tab, or too late: nothing to say, and a request that came since waits on.
        $this->asksFor([]);
        $before = $this->session->getPayload(OsAgentRequestSegment::class)->getId();
        $this->asksFor([]);
        self::assertSame('/os', $this->chooses($admins, $before, AgentAnswerPayload::CLOSE));
        $asked = $this->session->getPayload(OsAgentRequestSegment::class);
        self::assertNotSame('', $asked->getQuery());
        $asked->setAskedAt($asked->getAskedAt() - OsAgentConnection::WAITS_SECONDS - 5);
        $this->session->setPayload($asked);
        self::assertSame('/os', $this->chooses($admins, $asked->getId(), AgentAnswerPayload::CLOSE));
        self::assertSame(['', ''], [$this->session->getPayload(OsAgentRequestSegment::class)->getQuery(), $this->session->getPayload(OsAgentRequestSegment::class)->getRefusal()]);
    }

    #[Test]
    public function a_request_whose_time_is_up_signs_nobody_out(): void
    {
        $this->ask();
        $boss = new UserPrincipal(new PlatformUser(id: 'b', email: 'boss@cloud.test', passwordHash: 'x', displayName: 'Boss', role: UserRole::Owner));
        $id = $this->session->getPayload(OsAgentRequestSegment::class)->getId();

        self::assertNotNull($this->agents->forAnotherAccount($this->session, self::ISSUER, $boss, $id, $this->now->modify('+600 seconds')));
        self::assertNull($this->agents->forAnotherAccount($this->session, null, $boss, $id, $this->now));
        self::assertNull($this->agents->forAnotherAccount($this->session, self::ISSUER, $boss, '', $this->now));
        self::assertNull($this->agents->forAnotherAccount($this->session, self::ISSUER, $boss, $id, $this->now->modify('+601 seconds')));
        self::assertStringContainsString('no longer open', $this->agents->dialog($this->session, self::ISSUER, $boss, $this->now)['refusal'] ?? '', 'and they are told');
    }

    #[Test]
    public function a_request_waits_ten_minutes(): void
    {
        $this->ask();
        $dialog = $this->dialog();
        $late = $this->now->modify('+601 seconds');

        self::assertNull($this->answer($dialog, true, $late));
        self::assertStringContainsString('no longer open', $this->agents->dialog($this->session, self::ISSUER, $this->anna(), $late)['refusal'] ?? '');

        $this->ask();
        self::assertNull($this->agents->dialog($this->session, self::ISSUER, $this->anna(), $late), 'too late to ask');
        self::assertSame(0, $this->issued());
    }

    /** @return array{PlatformUser, OsAdminSession} the account, and the console of the clinic's site that knows it */
    private function consoleOf(PlatformUser $user, ?ActingAsUser $acts = null): array
    {
        $users = $this->createStub(PlatformUserRepositoryInterface::class);
        $users->method('findById')->willReturnCallback(static fn (string $id): ?PlatformUser => $id === $user->getId() ? $user : null);

        return [$user, $this->createWithDependencies(OsAdminSession::class, [
            'users' => $users, 'tenants' => (new \ReflectionProperty($this->agents, 'tenants'))->getValue($this->agents),
            'preferences' => $this->createWithDependencies(OsPreferences::class, ['settings' => $this->createStub(SettingsStoreInterface::class)]),
        ] + ($acts === null ? [] : ['acts' => $acts]))];
    }

    /** Where a button of the dialog takes a person whose account may not connect it. */
    private function chooses(OsAdminSession $admins, string $asked, string $answer): ?string
    {
        $payload = new AgentAnswerPayload();
        $payload->setAsked($asked);
        $payload->setAnswer($answer);

        return self::onTheSite(function () use ($admins, $payload): ?string {
            $request = new Request('POST', AgentAnswerPayload::PATH, ['Host' => 'clinic.example'], [], [], [], []);
            $handler = $this->createWithDependencies(AgentAnswerHandler::class, [
                'session' => $this->session, 'request' => $request, 'agents' => $this->agents, 'policy' => new OsAuthPolicy(), 'admins' => $admins,
            ]);

            return $this->address($handler->handle($payload, new ResourceResponse()));
        });
    }

    /** @param array<string, mixed> $change */
    private function ask(array $change = []): ?string
    {
        return $this->agents->ask($this->session, self::ISSUER, self::query($change), $this->now);
    }

    /** @param array<string, mixed> $change */
    private static function query(array $change = []): string
    {
        return http_build_query(array_filter($change + [
            'response_type' => 'code', 'client_id' => self::KNOWN, 'redirect_uri' => self::CLAUDE, 'state' => 'a b&c',
            'code_challenge' => self::CHALLENGE, 'code_challenge_method' => 'S256', 'resource' => self::ISSUER . '/mcp', 'scope' => 'mcp',
        ], static fn (mixed $v): bool => $v !== null));
    }

    /** @return array<string, mixed> */
    private function dialog(): array
    {
        return $this->agents->dialog($this->session, self::ISSUER, $this->anna(), $this->now) ?? self::fail('nothing is asked');
    }

    /** @param array<string, mixed> $dialog */
    private function answer(array $dialog, bool $allowed, ?\DateTimeImmutable $at = null): ?string
    {
        $id = $dialog['id'] ?? null;
        self::assertIsString($id);

        return $this->agents->answer($this->session, self::ISSUER, $this->anna(), $id, $allowed, $at ?? $this->now);
    }

    /**
     * Where the browser goes from the link of an application.
     *
     * @param array<string, mixed> $change
     */
    private function asksFor(array $change): ?string
    {
        return self::onTheSite(function () use ($change): ?string {
            $sent = self::query($change);
            parse_str($sent, $parsed);
            $request = new Request('GET', '/oauth/authorize', ['Host' => 'clinic.example'], $parsed, [], ['query_string' => $sent], []);
            $handler = $this->createWithDependencies(AgentAskHandler::class, ['session' => $this->session, 'request' => $request, 'agents' => $this->agents, 'policy' => new OsAuthPolicy()]);

            return $this->address($handler->handle(new AgentAskPayload(), new ResourceResponse()));
        });
    }

    /**
     * With the clinic's address as the project states it, and the server on for the clinic alone: to the framework's own
     * store, which knows no site here, there is no server.
     *
     * @template T
     * @param \Closure(): T $do
     * @return T
     */
    private static function onTheSite(\Closure $do): mixed
    {
        $before = ['OAUTH_SERVER' => getenv('OAUTH_SERVER'), 'TENANT_CLINIC_PUBLIC_DOMAIN' => getenv('TENANT_CLINIC_PUBLIC_DOMAIN')];
        putenv('OAUTH_SERVER=clinic');
        putenv('TENANT_CLINIC_PUBLIC_DOMAIN=clinic.example');
        try {
            return $do();
        } finally {
            foreach ($before as $name => $value) {
                putenv($value === false ? $name : $name . '=' . $value);
            }
        }
    }

    /** Where the browser is told to go, as the response leaves the site. */
    private function address(ResourceResponse $resource): ?string
    {
        $route = new DiscoveredRoute(path: '/os/agent', methods: ['POST'], name: 'agent', requestClass: 'Stub\\Payload', responseClass: null,
            handlers: [], type: 'http_request', transport: null, produces: null, consumes: null, module: 'stub');
        $response = (new ResponseRenderer())->render($resource, null, new Request('POST', '/os/agent', ['Host' => 'clinic.example'], [], [], [], []), $route);
        self::assertTrue($response instanceof HttpResponse || $response instanceof ResourceResponse);
        self::assertSame(303, $response->getStatusCode());
        $location = $response->getHeaders()['Location'] ?? null;

        return is_string($location) ? $location : null;
    }

    /** What the desktop says when nothing waits any more. */
    private function refusal(): string
    {
        $refusal = $this->dialog()['refusal'] ?? null;
        self::assertIsString($refusal);

        return $refusal;
    }

    private function anna(): UserPrincipal
    {
        return new UserPrincipal(new PlatformUser(id: self::ANNA, email: 'anna@clinic.test', passwordHash: 'x', displayName: 'Anna', tenantId: 'clinic', role: UserRole::Member));
    }

    private function issued(): int
    {
        return count($this->orm->getAdapter()->execute('SELECT id FROM api_oauth_codes')->rows);
    }

    /** @return array<string, string> */
    private static function returned(?string $url, string $to): array
    {
        self::assertStringStartsWith($to . '?', (string) $url);
        parse_str((string) parse_url((string) $url, PHP_URL_QUERY), $query);

        $given = [];
        foreach ($query as $name => $value) {
            self::assertIsString($value);
            $given[(string) $name] = $value;
        }

        return $given;
    }
}
