<?php

declare(strict_types=1);

namespace Semitexa\Os\Tests\Unit\Handler;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Auth\Context\AuthContextStore;
use Semitexa\Core\Auth\AuthenticatableInterface;
use Semitexa\Core\Auth\AuthResult;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Os\Application\Handler\PayloadHandler\PreferencesHandler;
use Semitexa\Os\Application\Handler\PayloadHandler\PreferencesUpdateHandler;
use Semitexa\Os\Application\Payload\Request\PreferencesPayload;
use Semitexa\Os\Application\Payload\Request\PreferencesUpdatePayload;
use Semitexa\Os\Application\Service\InputLayoutStore;
use Semitexa\Os\Application\Service\OsPersonalSetting;
use Semitexa\Os\Application\Service\OsPreferences;
use Semitexa\Platform\Settings\Domain\Contract\SettingsStoreInterface;
use Semitexa\Platform\User\Auth\UserPrincipal;
use Semitexa\Platform\User\Domain\Enum\UserRole;
use Semitexa\Platform\User\Domain\Model\PlatformUser;
use Semitexa\Platform\User\Domain\Model\UserAct;
use Semitexa\Testing\Traits\BuildsContainerManagedObjects;

/**
 * Review, os#69: a member's shell reads GET /os/preferences, so a choice the POST refused was put
 * back by the next refresh. A member saves what is theirs; the assistant's name stays the site's.
 */
final class MemberPreferencesUpdateTest extends TestCase
{
    use BuildsContainerManagedObjects;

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
    public function a_member_saves_their_own_theme_and_reads_it_back(): void
    {
        [$handler, $prefs] = self::handler(self::settings());
        $this->signIn('mira', UserRole::Member);

        $body = self::post($handler, theme: 'light');

        self::assertTrue($body['ok']);
        self::assertSame('light', $prefs->all()['theme_mode']);
        $this->signIn('olena', UserRole::Member);
        self::assertSame('auto', $prefs->all()['theme_mode'], 'another member keeps the default');
    }

    /** tk-os-back-brings-the-desktop-of-who-signed-out: a desktop the browser kept alive asks whether it is still theirs. */
    #[Test]
    public function what_is_read_says_whose_it_is_by_the_desktop_s_own_mark(): void
    {
        $settings = self::settings();
        [$written, $prefs] = self::handler($settings);
        $handler = $this->createWithDependencies(PreferencesHandler::class, [
            'prefs' => $prefs,
            'inputLayouts' => (new \ReflectionProperty($written, 'inputLayouts'))->getValue($written),
        ]);
        $whose = static function () use ($handler): string {
            $answer = json_decode($handler->handle(new PreferencesPayload(), new ResourceResponse())->getContent(), true, 512, JSON_THROW_ON_ERROR);
            self::assertIsArray($answer);
            self::assertIsString($answer['account'] ?? null);

            return $answer['account'];
        };

        $this->signIn('mira', UserRole::Member);
        $mira = $whose();
        self::assertSame(OsPersonalSetting::mark(OsPersonalSetting::DESKTOP), $mira);
        self::assertStringNotContainsString('mira', $mira);
        $this->signIn('olena', UserRole::Member);
        self::assertNotSame($mira, $whose());
    }

    #[Test]
    public function a_member_does_not_rename_the_site_s_assistant(): void
    {
        [$handler, $prefs] = self::handler($settings = self::settings());
        $settings->set('os', 'assistant_name', 'Sage');
        $this->signIn('mira', UserRole::Member);

        $body = self::post($handler, assistant: 'Mine', theme: 'light');

        self::assertSame(['ok' => false, 'error' => "The assistant's name is the site's: a member does not change it."], $body);
        self::assertSame('Sage', $prefs->all()['assistant_name']);
        self::assertSame('auto', $prefs->all()['theme_mode'], 'nothing in that request is applied');
    }

    /** Review, os#69: a request is applied whole or not at all. */
    #[Test]
    public function a_request_with_one_refused_value_saves_none_of_them(): void
    {
        [$handler, $prefs] = self::handler(self::settings());
        $this->signIn('mira', UserRole::Member);

        foreach (['timezone' => 'Mars/Olympus', 'layout' => 'xx', 'chill' => 'sleep', 'user' => "\x01\x02", 'theme' => 'neon'] as $what => $value) {
            $body = self::post($handler, theme: $what === 'theme' ? $value : 'light', timezone: $what === 'timezone' ? $value : '', layout: $what === 'layout' ? $value : '', chill: $what === 'chill' ? $value : '', user: $what === 'user' ? $value : '');
            self::assertFalse($body['ok'], $what);
            self::assertSame('auto', $prefs->all()['theme_mode'], $what . ': the valid theme beside it is not saved');
        }
        self::assertSame(['ok' => false, 'error' => 'Unknown timezone identifier: Mars/Olympus'], self::post($handler, theme: 'light', timezone: 'Mars/Olympus'));
        self::assertSame(['ok' => false, 'error' => 'Layout not enabled: xx.'], self::post($handler, theme: 'light', layout: 'xx'));
    }

    /** Review, os#69: a layout disabled between the check and the write refuses the request before anything is saved. */
    #[Test]
    public function a_layout_removed_after_the_check_refuses_before_the_name_is_saved(): void
    {
        $inner = self::settings();
        $reads = 0;
        // The first read (the check) sees uk enabled; every later one, as after a concurrent removal, does not.
        $settings = new class ($inner, $reads) implements SettingsStoreInterface {
            public function __construct(private SettingsStoreInterface $inner, private int &$reads) // @phpstan-ignore semitexa.injectionViaConstructor
            {
            }

            public function get(string $moduleKey, string $key): mixed { return $this->inner->get($moduleKey, $key); }

            public function getForUser(string $moduleKey, string $key, string $userId): mixed
            {
                if ($key === 'input_layouts') {
                    return ++$this->reads === 1 ? '{"layouts":["en","uk"],"active":"en"}' : '{"layouts":["en"],"active":"en"}';
                }

                return $this->inner->getForUser($moduleKey, $key, $userId);
            }

            public function set(string $moduleKey, string $key, mixed $value): void { $this->inner->set($moduleKey, $key, $value); }
            public function setForUser(string $moduleKey, string $key, mixed $value, string $userId): void { $this->inner->setForUser($moduleKey, $key, $value, $userId); }
            public function claim(string $moduleKey, string $key, mixed $expected, mixed $next): bool { return false; }
            /** @return array<string, mixed> */
            public function getAll(string $moduleKey): array { return []; }
            /** @return array<string, mixed> */
            public function getAllForUser(string $moduleKey, string $userId): array { return []; }
            public function remove(string $moduleKey, string $key): void {}
            public function removeForUser(string $moduleKey, string $key, string $userId): void {}
            public function has(string $moduleKey, string $key): bool { return false; }
            public function hasForUser(string $moduleKey, string $key, string $userId): bool { return false; }
        };
        [$handler, $prefs] = self::handler($settings);
        $this->signIn('mira', UserRole::Member);

        $body = self::post($handler, layout: 'uk', user: 'Mira');

        self::assertSame(['ok' => false, 'error' => 'Layout not enabled: uk.'], $body);
        self::assertSame('', $prefs->all()['user_name'], 'the name beside it is not saved');
    }

    /** The browser is the owner's then, and so is its zone: the user's calendar and plans would follow it. */
    #[Test]
    public function an_owner_acting_as_a_user_leaves_them_their_time_zone(): void
    {
        [$handler, $prefs] = self::handler(self::settings());
        $this->signIn('mira', UserRole::Member);
        self::assertTrue(self::post($handler, timezone: 'Europe/Kyiv')['ok']);

        $this->signIn('mira', UserRole::Member, new UserAct('a', 'boss', 'mira', 'museum', 'x', new \DateTimeImmutable(), new \DateTimeImmutable('+1 hour')));
        $refused = ['ok' => false, 'error' => "The time zone is the user's own: leave their account first."];
        self::assertSame($refused, self::post($handler, theme: 'light', timezone: 'America/New_York'));
        self::assertSame($refused, self::post($handler, timezone: 'Mars/Olympus'), 'whatever it is');
        self::assertSame(['Europe/Kyiv', 'auto'], [$prefs->all()['timezone'], $prefs->all()['theme_mode']], 'nothing of either was written');
        self::assertTrue(self::post($handler, theme: 'light')['ok'], 'the rest is what the owner came for');

        $this->signIn('mira', UserRole::Member);
        self::assertTrue(self::post($handler, timezone: 'America/New_York')['ok']);
        self::assertSame('America/New_York', $prefs->all()['timezone'], 'she moved');
    }

    #[Test]
    public function an_admin_still_renames_the_assistant(): void
    {
        [$handler, $prefs] = self::handler(self::settings());
        $this->signIn('ada', UserRole::Admin);

        self::assertTrue(self::post($handler, assistant: 'Sage')['ok']);
        self::assertSame('Sage', $prefs->all()['assistant_name']);
    }

    /** @return array<string, mixed> */
    private static function post(PreferencesUpdateHandler $handler, string $assistant = '', string $theme = '', string $timezone = '', string $layout = '', string $chill = '', string $user = ''): array
    {
        $payload = new PreferencesUpdatePayload();
        $payload->setAssistantName($assistant);
        $payload->setThemeMode($theme);
        $payload->setTimezone($timezone);
        $payload->setInputLayout($layout);
        $payload->setChillActivity($chill);
        $payload->setUserName($user);
        $body = json_decode((string) $handler->handle($payload, new ResourceResponse())->getContent(), true);
        self::assertIsArray($body);

        /** @var array<string, mixed> $body */
        return $body;
    }

    /** @return array{PreferencesUpdateHandler, OsPreferences} */
    private static function handler(SettingsStoreInterface $settings): array
    {
        $prefs = new OsPreferences();
        (new \ReflectionProperty($prefs, 'settings'))->setValue($prefs, $settings);
        (new \ReflectionProperty($prefs, 'localeOverride'))->setValue($prefs, '');
        $layouts = new InputLayoutStore();
        (new \ReflectionProperty($layouts, 'settings'))->setValue($layouts, $settings);
        $handler = new PreferencesUpdateHandler();
        (new \ReflectionProperty($handler, 'prefs'))->setValue($handler, $prefs);
        (new \ReflectionProperty($handler, 'inputLayouts'))->setValue($handler, $layouts);

        return [$handler, $prefs];
    }

    private function signIn(string $id, UserRole $role, ?UserAct $act = null): void
    {
        AuthContextStore::setUser(new UserPrincipal(new PlatformUser(id: $id, email: $id . '@example.test', passwordHash: 'x', tenantId: 'museum', role: $role), $act));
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
