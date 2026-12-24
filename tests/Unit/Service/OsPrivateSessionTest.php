<?php

declare(strict_types=1);

namespace Semitexa\Os\Tests\Unit\Service;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Auth\Context\AuthContextStore;
use Semitexa\Core\Auth\AuthenticatableInterface;
use Semitexa\Core\Auth\AuthResult;
use Semitexa\Os\Application\Service\OsSessionStore;
use Semitexa\Os\Domain\Enum\IntentDecision;
use Semitexa\Os\Domain\Model\IntentOutcome;
use Semitexa\Platform\Settings\Domain\Contract\SettingsStoreInterface;
use Semitexa\Platform\User\Auth\UserPrincipal;
use Semitexa\Platform\User\Domain\Enum\UserRole;
use Semitexa\Platform\User\Domain\Model\PlatformUser;

/**
 * The session log, what a person asked the assistant and what ran, is their
 * own (tk-osbase-isolation-suite): it feeds "continue where you were" and the
 * suggestions, and a colleague is shown neither. The site's log from before it
 * was per person stays the owner's and the admins'.
 */
final class OsPrivateSessionTest extends TestCase
{
    private ?AuthenticatableInterface $userBefore = null;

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
    public function what_one_person_asked_the_other_is_not_shown(): void
    {
        $session = self::session($settings = self::settings());

        $this->signIn('anna');
        $session->record(new IntentOutcome('open my tax report', IntentDecision::Executed, skill: 'open-app'));
        $this->signIn('bohdan');
        $session->record(new IntentOutcome('what is the weather', IntentDecision::Answer));

        self::assertSame(['what is the weather'], self::intents($session));
        $his = $session->snapshot();
        self::assertArrayHasKey('last_skill', $his);
        self::assertNull($his['last_skill'], 'anna\'s skill is not his last one');
        $this->signIn('anna');
        self::assertSame(['open my tax report'], self::intents($session));
        self::assertSame('open-app', $session->snapshot()['last_skill'] ?? null);
        self::assertNull($settings->get('os', 'session'), 'the site log is untouched');
    }

    #[Test]
    public function the_shared_log_from_before_stays_with_the_owner_and_admins(): void
    {
        $settings = self::settings();
        $settings->set('os', 'session', (string) json_encode(['events' => [['intent' => 'the operator\'s question', 'decision' => 'answer']]]));
        $session = self::session($settings);

        foreach ([UserRole::Owner, UserRole::Admin] as $role) {
            $this->signIn('olena', $role);
            self::assertSame(['the operator\'s question'], self::intents($session), $role->value);
        }
        foreach ([UserRole::Editor, UserRole::Member] as $role) {
            $this->signIn('anna', $role);
            self::assertSame([], self::intents($session), $role->value . ' is not shown the operator\'s questions');
        }
    }

    /**
     * The site's log is shown to a manager, never copied into their own: once
     * they are made an editor they see only what they asked (CodeRabbit, os#51).
     */
    #[Test]
    public function a_manager_s_own_log_never_takes_a_copy_of_the_site_s(): void
    {
        $settings = self::settings();
        $settings->set('os', 'session', (string) json_encode(['events' => [['at' => '2026-12-01T10:00:00+00:00', 'intent' => 'the operator\'s question', 'decision' => 'answer']]]));
        $session = self::session($settings);

        $this->signIn('olena', UserRole::Admin);
        self::assertSame(['the operator\'s question'], self::intents($session), 'an admin with no history of her own is shown the site\'s');
        $session->record(new IntentOutcome('my own question', IntentDecision::Answer));
        self::assertSame(['my own question'], self::intents($session), 'once she has her own, it alone is "her" history (CodeRabbit, os#52)');
        self::assertSame('my own question', $session->snapshot()['last_intent'], 'and her last visit is hers');

        $this->signIn('olena', UserRole::Editor);
        self::assertSame(['my own question'], self::intents($session), 'made an editor, she keeps only her own');
        $this->signIn('ivan', UserRole::Editor);
        self::assertSame([], self::intents($session), 'an editor is never shown the site\'s log');
    }

    #[Test]
    public function with_nobody_signed_in_the_site_s_log_is_read_and_written(): void
    {
        $settings = self::settings();
        $session = self::session($settings);
        AuthContextStore::clear();
        $session->record(new IntentOutcome('from the desktop', IntentDecision::Answer));

        self::assertSame(['from the desktop'], self::intents($session));
        self::assertIsString($settings->get('os', 'session'));
        self::assertStringContainsString('from the desktop', $settings->get('os', 'session'));
    }

    /**
     * What a skill failed at is not something done: it came back as the last thing the person had done, and as a
     * habit offered to them again (CodeRabbit, os#85).
     */
    #[Test]
    public function a_skill_that_failed_is_not_in_the_history(): void
    {
        $session = self::session(self::settings());
        $this->signIn('anna');
        $session->record(new IntentOutcome('open my notes', IntentDecision::Executed, skill: 'open-app', exitCode: 0));
        $session->record(new IntentOutcome('attach a folder', IntentDecision::Executed, skill: 'attach-folder', exitCode: 1, error: 'Missing argument "folder".'));

        self::assertSame(['open my notes'], self::intents($session));
        self::assertSame(
            ['count' => 1, 'last_intent' => 'open my notes', 'last_skill' => 'open-app', 'recent' => [['intent' => 'open my notes', 'skill' => 'open-app', 'decision' => 'executed']]],
            array_diff_key($session->snapshot(), ['last_at' => true]),
        );
    }

    /** @return list<string> */
    private static function intents(OsSessionStore $session): array
    {
        return array_map(static fn (array $e): string => is_string($e['intent'] ?? null) ? $e['intent'] : '', $session->events());
    }

    private function signIn(string $id, UserRole $role = UserRole::Editor): void
    {
        AuthContextStore::setUser(new UserPrincipal(new PlatformUser(id: $id, email: $id . '@example.test', passwordHash: 'x', tenantId: $role === UserRole::Owner ? '' : 'museum', role: $role)));
    }

    private static function session(SettingsStoreInterface $settings): OsSessionStore
    {
        $session = new OsSessionStore();
        (new \ReflectionProperty($session, 'settings'))->setValue($session, $settings);

        return $session;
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
