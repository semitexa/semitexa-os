<?php

declare(strict_types=1);

namespace Semitexa\Os\Tests\Unit\Handler;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Core\Session\SessionInterface;
use Semitexa\Orm\Domain\Model\ConnectionConfig;
use Semitexa\Orm\OrmManager;
use Semitexa\Os\Application\Handler\PayloadHandler\SessionEndHandler;
use Semitexa\Os\Application\Handler\PayloadHandler\SettingsAppHandler;
use Semitexa\Os\Application\Payload\Request\SessionEndPayload;
use Semitexa\Os\Application\Payload\Request\SettingsAppPayload;
use Semitexa\Os\Application\Payload\Session\OsAdminSessionSegment;
use Semitexa\Os\Application\Service\OsAdminSession;
use Semitexa\Os\Application\Service\OsPreferences;
use Semitexa\Platform\Settings\Domain\Contract\SettingsStoreInterface;
use Semitexa\Platform\User\Application\Service\SecurityJournal;
use Semitexa\Platform\User\Application\Service\SignInRegistry;
use Semitexa\Platform\User\Domain\Contract\PlatformUserRepositoryInterface;
use Semitexa\Platform\User\Domain\Enum\SecurityEventKind;
use Semitexa\Platform\User\Domain\Enum\UserRole;
use Semitexa\Platform\User\Domain\Model\PlatformUser;
use Semitexa\Testing\Traits\BuildsContainerManagedObjects;

/**
 * An account sees its own sessions and security events in Settings, and ends sessions it does
 * not recognise (tk-osbase-account-security): the real registry and journal, on SQLite.
 */
final class SettingsSessionsTest extends TestCase
{
    use BuildsContainerManagedObjects;

    private OrmManager $orm;
    private SignInRegistry $registry;
    private SecurityJournal $journal;
    private OsPreferences $prefs;
    private OsAdminSession $admins;

    protected function setUp(): void
    {
        $this->orm = new OrmManager(config: new ConnectionConfig(driver: 'sqlite', sqliteMemory: true));
        $this->orm->getAdapter()->execute(
            'CREATE TABLE platform_user_sign_in (
                handle_hash CHAR(64) PRIMARY KEY, id CHAR(32) NOT NULL UNIQUE, user_id VARCHAR(36) NOT NULL,
                tenant_id VARCHAR(64) NOT NULL, credential_version INT NOT NULL DEFAULT 0,
                started_at DATETIME NOT NULL, last_seen_at DATETIME NOT NULL, client VARCHAR(64) NOT NULL,
                ended_at DATETIME NULL, ended_reason VARCHAR(32) NULL
            )',
        );
        $this->orm->getAdapter()->execute(
            'CREATE TABLE platform_user_security_event (
                id CHAR(32) PRIMARY KEY, user_id VARCHAR(36) NOT NULL, tenant_id VARCHAR(64) NOT NULL,
                kind VARCHAR(32) NOT NULL, at DATETIME NOT NULL, client VARCHAR(64) NOT NULL, detail TEXT NOT NULL
            )',
        );
        $this->journal = new SecurityJournal();
        (new \ReflectionProperty($this->journal, 'orm'))->setValue($this->journal, $this->orm);
        $this->registry = new SignInRegistry();
        (new \ReflectionProperty($this->registry, 'orm'))->setValue($this->registry, $this->orm);
        (new \ReflectionProperty($this->registry, 'journal'))->setValue($this->registry, $this->journal);
        $users = new class ([self::account('alice'), self::account('bob'), self::issued('carol')]) implements PlatformUserRepositoryInterface {
            /** @param list<PlatformUser> $all */
            public function __construct(private array $all) {}
            public function update(PlatformUser $user): void {}
            public function save(PlatformUser $user): void {}
            public function findById(string $id): ?PlatformUser
            {
                foreach ($this->all as $user) {
                    if ($user->getId() === $id) {
                        return $user;
                    }
                }

                return null;
            }
            public function findByEmail(string $email, ?string $tenantId = null): ?PlatformUser { return null; }
            public function findAll(?string $tenantId = null, bool $includeDisabled = false): array { return $this->all; }
            public function delete(string $id): void {}
        };
        $this->prefs = $this->createWithDependencies(OsPreferences::class, ["settings" => self::settingsStore()]);
        $this->admins = $this->createWithDependencies(OsAdminSession::class, ['users' => $users, 'signIns' => $this->registry, 'preferences' => $this->prefs]);
    }

    protected function tearDown(): void
    {
        $this->orm->shutdown();
    }

    #[Test]
    public function the_list_shows_the_account_s_sessions_this_one_marked_and_no_handle(): void
    {
        $laptop = $this->signIn('alice', 'Firefox on Linux');
        $phone = $this->signIn('alice', 'Safari on iOS');

        $html = $this->settings($laptop);

        self::assertStringContainsString('Firefox on Linux', $html);
        self::assertStringContainsString('Safari on iOS', $html);
        self::assertSame(1, substr_count($html, 'This session'));
        self::assertSame(1, substr_count($html, 'class="quiet end-session"'), 'the other session can be ended, this one is marked');
        self::assertStringContainsString('id="end-others"', $html);
        self::assertSame(2, substr_count($html, ' · last seen '), 'two session rows, no more, no fewer');
        $sessions = [$laptop, $phone];
        foreach ($sessions as $session) {
            $handle = (string) $this->admins->signInHandle($session);
            self::assertNotSame('', $handle);
            self::assertStringNotContainsString($handle, $html, 'a session\'s handle never reaches the page');
            self::assertStringNotContainsString(hash('sha256', $handle), $html);
        }
        self::assertStringContainsString('Security activity', $html);
        self::assertSame(2, substr_count($html, 'Signed in<span class="when">'), 'both sign-ins are journaled and shown');
    }

    /** Owner's decision, 23.12: the client reads who let an agent in. Of a changed email the journal keeps an account id, which is not shown. */
    #[Test]
    public function the_security_activity_names_who_let_an_agent_in(): void
    {
        $laptop = $this->signIn('alice', 'Firefox on Linux');
        $now = new \DateTimeImmutable();
        $this->journal->record('alice', 'default', SecurityEventKind::OwnerConnectedAgent, '', $now, ['act' => 'a1', 'name' => 'Claude Code', 'days' => 7, 'by' => 'Boss <b>']);
        $this->journal->record('alice', 'default', SecurityEventKind::OwnerConnectedAgent, '', $now, ['act' => 'a2', 'name' => 'Nameless giver', 'days' => 7]);
        $this->journal->record('alice', 'default', SecurityEventKind::EmailChanged, '', $now, ['by' => 'account-17']);

        $html = $this->settings($laptop);

        self::assertStringContainsString('Owner connected an agent: Claude Code, by Boss &lt;b&gt;<span class="when">', $html);
        self::assertStringContainsString('Owner connected an agent: Nameless giver<span class="when">', $html);
        self::assertStringContainsString('Email changed<span class="when">', $html);
        self::assertStringNotContainsString('account-17', $html);
    }

    /** Owner's decision, 27.12: an account reads who switched it off, once it is let in again. */
    #[Test]
    public function the_security_activity_names_who_switched_the_account_off(): void
    {
        $laptop = $this->signIn('alice', 'Firefox on Linux');
        $now = new \DateTimeImmutable();
        $this->journal->record('alice', 'default', SecurityEventKind::Disabled, '', $now, ['sessions_ended' => 0, 'by' => 'account-17', 'name' => 'Boss <b>']);
        $this->journal->record('alice', 'default', SecurityEventKind::Disabled, '', $now, ['sessions_ended' => 0, 'by' => 'console']);

        $html = $this->settings($laptop);

        self::assertStringContainsString('Account disabled by an administrator: Boss &lt;b&gt;<span class="when">', $html);
        self::assertStringContainsString('Account disabled by an administrator<span class="when">', $html);
        self::assertStringNotContainsString('account-17', $html);
    }

    #[Test]
    public function the_security_activity_says_what_was_done_with_a_connection_to_a_model_provider(): void
    {
        $laptop = $this->signIn('alice', 'Firefox on Linux');
        foreach (['added', 'changed', 'key_changed', 'used', 'removed', 'of a later release'] as $did) {
            $this->journal->record('alice', 'default', SecurityEventKind::ModelConnection, '', new \DateTimeImmutable(), ['did' => $did, 'name' => 'Main <b>', 'provider' => 'gemini']);
        }

        preg_match_all('~<li><span class="what">([^<]+): Main &lt;b&gt;<span class="when">~', $this->settings($laptop), $said);
        self::assertEqualsCanonicalizing([
            'You connected an AI provider', 'You changed a connection to an AI provider', 'You changed the key of an AI provider',
            'You chose which AI provider is used', 'You removed a connection to an AI provider', 'A connection to an AI provider changed',
        ], $said[1]);
    }

    #[Test]
    public function the_page_is_never_kept_by_the_browser_and_an_issued_password_sees_no_records(): void
    {
        $laptop = $this->signIn('alice', 'Firefox on Linux');

        self::assertSame('no-store', $this->response($laptop)->getHeaders()['Cache-Control'] ?? null);

        $issued = self::session();
        $this->admins->signIn($issued, self::issued('carol'), 'Firefox on Linux');
        $html = (string) $this->response($issued)->getContent();
        self::assertStringContainsString('id="password-form" data-must-change="1"', $html);
        self::assertStringNotContainsString('Sessions</h3>', $html);
        self::assertStringNotContainsString('Security activity', $html);
    }

    #[Test]
    public function another_account_s_settings_hold_nothing_of_this_one(): void
    {
        $this->signIn('alice', 'Firefox on Linux');
        $bob = $this->signIn('bob', 'Chrome on Windows');

        $html = $this->settings($bob);

        self::assertStringContainsString('Chrome on Windows', $html);
        self::assertStringNotContainsString('Firefox on Linux', $html);
        self::assertSame(1, substr_count($html, 'Signed in<span class="when">'));
    }

    #[Test]
    public function ending_the_other_session_signs_it_out_at_its_next_request_and_is_journaled(): void
    {
        $laptop = $this->signIn('alice', 'Firefox on Linux');
        $phone = $this->signIn('alice', 'Safari on iOS');
        preg_match('/data-session="([0-9a-f]+)"/', $this->settings($laptop), $m);
        self::assertArrayHasKey(1, $m);

        $answer = $this->end($laptop, id: $m[1]);

        self::assertSame(200, $answer->getStatusCode());
        self::assertNull($this->admins->current($phone));
        self::assertSame('alice', $this->admins->current($laptop)?->getId());
        $kinds = array_map(static fn ($e): SecurityEventKind => $e->kind, $this->journal->of('alice'));
        self::assertContains(SecurityEventKind::SessionEnded, $kinds, 'the ending is journaled (same-second entries have no order)');
    }

    #[Test]
    public function ending_all_others_keeps_this_one(): void
    {
        $laptop = $this->signIn('alice', 'Firefox on Linux');
        $phone = $this->signIn('alice', 'Safari on iOS');
        $tablet = $this->signIn('alice', 'Chrome on Android');

        self::assertSame(['ok' => true, 'ended' => 2], json_decode((string) $this->end($laptop, others: true)->getContent(), true));

        self::assertNull($this->admins->current($phone));
        self::assertNull($this->admins->current($tablet));
        self::assertSame('alice', $this->admins->current($laptop)?->getId());
    }

    #[Test]
    public function another_account_s_session_cannot_be_ended_by_its_id(): void
    {
        $laptop = $this->signIn('alice', 'Firefox on Linux');
        $this->signIn('alice', 'Safari on iOS');
        $bob = $this->signIn('bob', 'Chrome on Windows');
        preg_match('/data-session="([0-9a-f]+)"/', $this->settings($laptop), $m);
        self::assertArrayHasKey(1, $m);

        self::assertSame(404, $this->end($bob, id: $m[1])->getStatusCode());
        self::assertCount(2, $this->registry->list(self::account('alice'), '', 3600, new \DateTimeImmutable()));
    }

    private function signIn(string $who, string $client): SessionInterface
    {
        $session = self::session();
        $this->admins->signIn($session, self::account($who), $client);

        return $session;
    }

    private function settings(SessionInterface $session): string
    {
        return (string) $this->response($session)->getContent();
    }

    private function response(SessionInterface $session): ResourceResponse
    {
        $handler = $this->createWithDependencies(SettingsAppHandler::class, [
            'prefs' => $this->prefs,
            'admins' => $this->admins,
            'signIns' => $this->registry,
            'journal' => $this->journal,
        ]);
        (new \ReflectionProperty($handler, 'session'))->setValue($handler, $session);

        return $handler->handle(new SettingsAppPayload(), new ResourceResponse());
    }

    private function end(SessionInterface $session, string $id = '', bool $others = false): ResourceResponse
    {
        $handler = $this->createWithDependencies(SessionEndHandler::class, [
            'admins' => $this->admins,
            'signIns' => $this->registry,
            'journal' => $this->journal,
        ]);
        (new \ReflectionProperty($handler, 'session'))->setValue($handler, $session);
        $payload = new SessionEndPayload();
        $payload->setId($id);
        $payload->setOthers($others);
        self::assertSame([], $payload->validate());

        return $handler->handle($payload, new ResourceResponse());
    }

    private static function account(string $id): PlatformUser
    {
        return new PlatformUser(id: $id, email: $id . '@museum.test', passwordHash: 'x', displayName: ucfirst($id), role: UserRole::Member, tenantId: 'museum');
    }

    private static function issued(string $id): PlatformUser
    {
        return new PlatformUser(id: $id, email: $id . '@museum.test', passwordHash: 'x', role: UserRole::Member, tenantId: 'museum', passwordIssuedByOperator: true);
    }

    private static function session(): SessionInterface
    {
        return new class (new OsAdminSessionSegment()) implements SessionInterface {
            public function __construct(private OsAdminSessionSegment $segment) {}
            public function getPayload(string $payloadClass): object { return $payloadClass === OsAdminSessionSegment::class ? $this->segment : new $payloadClass(); } // @phpstan-ignore return.type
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
    }

    private static function settingsStore(): SettingsStoreInterface
    {
        return new class implements SettingsStoreInterface {
            /** @var array<string, mixed> */
            private array $values = [];
            public function get(string $moduleKey, string $key): mixed { return $this->values[$key] ?? null; }
            public function set(string $moduleKey, string $key, mixed $value): void { $this->values[$key] = $value; }
            public function getForUser(string $moduleKey, string $key, string $userId): mixed { return $this->get($moduleKey, $key); }
            public function setForUser(string $moduleKey, string $key, mixed $value, string $userId): void { $this->set($moduleKey, $key, $value); }
            public function claim(string $moduleKey, string $key, mixed $expected, mixed $next): bool { return false; }
            /** @return array<string, mixed> */
            public function getAll(string $moduleKey): array { return $this->values; }
            /** @return array<string, mixed> */
            public function getAllForUser(string $moduleKey, string $userId): array { return $this->values; }
            public function remove(string $moduleKey, string $key): void { unset($this->values[$key]); }
            public function removeForUser(string $moduleKey, string $key, string $userId): void { $this->remove($moduleKey, $key); }
            public function has(string $moduleKey, string $key): bool { return isset($this->values[$key]); }
            public function hasForUser(string $moduleKey, string $key, string $userId): bool { return $this->has($moduleKey, $key); }
        };
    }
}
