<?php

declare(strict_types=1);

namespace Semitexa\Os\Tests\Unit\Branding;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Auth\Context\AuthContextStore;
use Semitexa\Core\Auth\AuthenticatableInterface;
use Semitexa\Core\Auth\AuthResult;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Os\Application\Handler\PayloadHandler\SettingsAppHandler;
use Semitexa\Os\Application\Handler\PayloadHandler\SiteSkinUpdateHandler;
use Semitexa\Os\Application\Payload\Request\SiteSkinUpdatePayload;
use Semitexa\Os\Application\Payload\Request\SkinPayload;
use Semitexa\Os\Application\Service\SkinStore;
use Semitexa\Os\Pipeline\OsAdminGate;
use Semitexa\Platform\Settings\Domain\Contract\SettingsStoreInterface;
use Semitexa\Platform\User\Auth\UserPrincipal;
use Semitexa\Platform\User\Domain\Enum\UserRole;
use Semitexa\Platform\User\Domain\Model\PlatformUser;

/**
 * tk-osbase-product-branding, scenario 4: when a site sets a default skin and a member has
 * chosen none, the member's shell uses the site's; a member's own skin stays theirs.
 */
final class OsSiteSkinTest extends TestCase
{
    private const SEA = ['--accent' => '#0a7ea4', '--os-bg' => '#04131a'];
    private const SAND = ['--accent' => '#c2853d'];

    /** @var array<string, mixed> */
    private array $data = [];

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
    public function a_member_with_no_skin_wears_the_sites_and_their_own_wins(): void
    {
        $skin = $this->skin();
        $this->signIn('maria', UserRole::Member);
        self::assertSame('', $skin->css(), 'nothing configured: the default look');

        $this->signIn('olena', UserRole::Owner);
        $skin->set(self::SEA, [], 'Sea');
        self::assertSame([200, ['ok' => true, 'label' => 'Shared']], $this->send('share'));

        $this->signIn('maria', UserRole::Member);
        self::assertSame(":root{\n  --accent: #0a7ea4;\n  --os-bg: #04131a;\n}\n", $skin->css(), 'the site\'s look');
        self::assertSame('', $skin->label(), 'the colours, never the author\'s label (a generated skin\'s is its prompt)');
        self::assertIsString($this->data['os/site_skin'] ?? null);
        self::assertStringContainsString('#0a7ea4', $this->data['os/site_skin'], 'the site\'s look holds the colours');
        self::assertStringNotContainsString('Sea', $this->data['os/site_skin']);

        $skin->set(self::SAND, [], 'Sand');
        self::assertSame(":root{\n  --accent: #c2853d;\n}\n", $skin->css(), 'her own skin is hers');
        $this->signIn('ivan', UserRole::Member);
        self::assertStringContainsString('#0a7ea4', $skin->css(), 'and nobody else\'s');

        $this->signIn('maria', UserRole::Member);
        $skin->clear();
        self::assertStringContainsString('#0a7ea4', $skin->css(), 'a reset goes back to the site\'s look');

        $this->signIn('olena', UserRole::Owner);
        self::assertSame([200, ['ok' => true, 'label' => null]], $this->send('clear'));
        $this->signIn('maria', UserRole::Member);
        self::assertSame('', $skin->css(), 'cleared: the default look again');
    }

    #[Test]
    public function sharing_without_a_skin_of_ones_own_changes_nothing(): void
    {
        $this->signIn('maria', UserRole::Member);
        $this->skin()->set(self::SAND, [], 'Sand');
        $before = $this->data;
        self::assertCount(1, $before, 'a member\'s own skin, not the admin\'s');

        $this->signIn('ivan', UserRole::Admin);
        self::assertSame(422, $this->send('share')[0]);
        self::assertSame($before, $this->data, 'nothing written');
        self::assertNull($this->skin()->siteDefaultLabel());
    }

    #[Test]
    public function the_skin_shared_before_skins_were_personal_is_worn_not_shared(): void
    {
        $this->data['os/skin'] = (string) json_encode(['dark' => self::SEA, 'light' => [], 'label' => 'Sea']);
        $before = $this->data;
        $skin = $this->skin();

        $this->signIn('olena', UserRole::Owner);
        self::assertStringContainsString('#0a7ea4', $skin->css(), 'the owner still wears it');
        self::assertSame(422, $this->send('share')[0], 'it is not her own skin to share');
        self::assertSame($before, $this->data, 'nothing written');

        $this->data['os/site_skin'] = (string) json_encode(['dark' => self::SAND, 'light' => [], 'label' => 'Sand']);
        self::assertStringContainsString('#c2853d', $skin->css(), 'the site\'s look comes before it');

        unset($this->data['os/site_skin']);
        $skin->clear();
        self::assertSame('', $skin->css(), 'her reset is the built-in look, not the old shared one');
        $this->data['os/site_skin'] = (string) json_encode(['dark' => self::SAND, 'light' => [], 'label' => 'Sand']);
        self::assertStringContainsString('#c2853d', $skin->css(), 'or the site\'s look when there is one');

        $this->signIn('maria', UserRole::Member);
        self::assertStringContainsString('#c2853d', $skin->css(), 'a member wears the site\'s look');
        unset($this->data['os/site_skin']);
        self::assertSame('', $skin->css(), 'and never the old shared one');
    }

    /**
     * tk-os-site-skin-desktop-mode: with sign-in off there is no account, the request's skin is the
     * console's own (os/skin) and already everyone's. Sharing it made a copy that a reset then
     * showed, and Settings has no Site look section to clear it from without an account.
     */
    #[Test]
    public function with_no_account_the_skin_is_already_everyones_and_nothing_is_shared(): void
    {
        AuthContextStore::clear();
        $skin = $this->skin();
        $skin->set(self::SEA, [], 'Sea');
        $before = $this->data;
        self::assertSame(['os/skin'], array_keys($before), 'the console\'s own skin');

        self::assertSame([422, [
            'ok' => false,
            'error' => 'No account is signed in: your skin is already the look of everyone on this console, so there is nothing to share.',
            'label' => null,
        ]], $this->send('share'));
        self::assertSame($before, $this->data, 'no copy written');
        self::assertFalse($skin->shareAsSiteDefault(), 'refused at the store too');

        // A copy made before this fix: the reset still shows the built-in look.
        $this->data['os/site_skin'] = (string) json_encode(['dark' => self::SAND, 'light' => [], 'label' => '']);
        self::assertStringContainsString('#0a7ea4', $skin->css(), 'its own skin, not the copy');
        $skin->clear();
        self::assertSame('', $this->data['os/skin'], 'reset');
        self::assertSame('', $skin->css(), 'the built-in look, never the copy nobody can clear from Settings');
        self::assertSame([200, ['ok' => true, 'label' => null]], $this->send('clear'), 'and the copy can still be cleared');
        self::assertArrayNotHasKey('os/site_skin', $this->data);
    }

    #[Test]
    public function a_member_may_fetch_the_skin_the_shell_wears(): void
    {
        self::assertTrue(OsAdminGate::roleOpens(UserRole::Member, SkinPayload::class), 'without it the site\'s look never reaches a member');
        self::assertFalse(OsAdminGate::roleOpens(UserRole::Member, SiteSkinUpdatePayload::class), 'sharing stays the staff\'s');
    }

    #[Test]
    public function a_skin_value_is_a_colour_never_a_fetch(): void
    {
        $skin = $this->skin();
        $this->signIn('olena', UserRole::Owner);
        $skin->set(['--accent' => '#0a7ea4', '--os-bg' => 'url(https://example.test/beacon)', '--os-text' => 'image-set("x.png" 1x)', '--os-surface-rgb' => '\\75 rl(x)'], [], '');
        $css = $skin->css();
        self::assertStringContainsString('--accent: #0a7ea4;', $css, 'a colour is kept');
        self::assertStringNotContainsString('url(', $css);
        self::assertStringNotContainsString('image-set', $css);
        self::assertStringNotContainsString('\\', $css, 'no escape that spells url( another way');
    }

    #[Test]
    public function the_action_is_named_never_implied(): void
    {
        $none = new SiteSkinUpdatePayload();
        self::assertArrayHasKey('action', $none->validate(), 'a body with no action is refused');
        foreach (['', 'Share', 'reset'] as $bad) {
            $payload = new SiteSkinUpdatePayload();
            $payload->setAction($bad);
            self::assertArrayHasKey('action', $payload->validate(), json_encode($bad) . ' is refused');
        }
        foreach ([SiteSkinUpdatePayload::SHARE, SiteSkinUpdatePayload::CLEAR] as $good) {
            $payload = new SiteSkinUpdatePayload();
            $payload->setAction($good);
            self::assertSame([], $payload->validate());
        }
    }

    #[Test]
    public function settings_shows_the_sites_look_to_its_owner(): void
    {
        $settings = new SettingsAppHandler();
        (new \ReflectionProperty(SettingsAppHandler::class, 'skin'))->setValue($settings, $this->skin());
        $field = new \ReflectionMethod(SettingsAppHandler::class, 'siteSkinField');
        $enc = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES);

        $none = $field->invoke($settings, $enc);
        self::assertIsString($none);
        self::assertStringContainsString('<span id="site-skin-now">The default look</span>', $none);
        self::assertStringContainsString('id="site-skin-clear" hidden>', $none, 'nothing to clear');

        $this->data['os/site_skin'] = (string) json_encode(['dark' => self::SEA, 'light' => [], 'label' => '<b>Sea</b>']);
        $shared = $field->invoke($settings, $enc);
        self::assertIsString($shared);
        self::assertStringContainsString('<span id="site-skin-now">&lt;b&gt;Sea&lt;/b&gt;</span>', $shared);
        self::assertStringContainsString('id="site-skin-clear">', $shared);

        $js = (string) file_get_contents(__DIR__ . '/../../../src/Application/Static/js/settings-app.js');
        self::assertStringContainsString("fetch('/os/site-skin'", $js);
        self::assertStringContainsString('body:JSON.stringify({action:action})', $js);
    }

    /**
     * settings-app.js is one script of `var`s: a name declared twice is one binding, and the later
     * section's element takes over the earlier one's handlers (pform on os#64, shint here).
     */
    #[Test]
    public function every_section_of_settings_js_names_its_own_variables(): void
    {
        $js = (string) file_get_contents(__DIR__ . '/../../../src/Application/Static/js/settings-app.js');
        $seen = [];
        foreach (explode("\n", $js) as $n => $line) {
            if (preg_match('/^ {0,2}var\s/', $line) !== 1) {
                continue;
            }
            preg_match_all('/(?:\bvar\s+|,\s*)([A-Za-z_$][\w$]*)\s*=(?!=)/', $line, $m);
            foreach ($m[1] as $name) {
                $seen[$name][] = $n + 1;
            }
        }
        self::assertArrayHasKey('skhint', $seen, 'the scan reads the section declarations');
        self::assertArrayHasKey('pform', $seen);
        self::assertSame([], array_filter($seen, static fn (array $lines): bool => count($lines) > 1), 'declared twice, at these lines');
    }

    /** @return array{int, mixed} */
    private function send(string $action): array
    {
        $handler = new SiteSkinUpdateHandler();
        (new \ReflectionProperty(SiteSkinUpdateHandler::class, 'skin'))->setValue($handler, $this->skin());
        $payload = new SiteSkinUpdatePayload();
        $payload->setAction($action);
        self::assertSame([], $payload->validate());
        $answer = $handler->handle($payload, new ResourceResponse());

        return [$answer->getStatusCode(), json_decode((string) $answer->getContent(), true)];
    }

    private function signIn(string $id, UserRole $role): void
    {
        AuthContextStore::clear();
        AuthContextStore::setUser(new UserPrincipal(new PlatformUser(id: $id, email: $id . '@example.test', passwordHash: 'x', tenantId: $role === UserRole::Owner ? '' : 'museum', role: $role)));
    }

    private function skin(): SkinStore
    {
        $skin = new SkinStore();
        $data = &$this->data;
        (new \ReflectionProperty(SkinStore::class, 'settings'))->setValue($skin, new class ($data) implements SettingsStoreInterface {
            /** @param array<string, mixed> $data */
            public function __construct(private array &$data) {}
            public function get(string $moduleKey, string $key): mixed { return $this->data["{$moduleKey}/{$key}"] ?? null; }
            public function set(string $moduleKey, string $key, mixed $value): void { $this->data["{$moduleKey}/{$key}"] = $value; }
            public function remove(string $moduleKey, string $key): void { unset($this->data["{$moduleKey}/{$key}"]); }
            public function has(string $moduleKey, string $key): bool { return isset($this->data["{$moduleKey}/{$key}"]); }
            public function getForUser(string $moduleKey, string $key, string $userId): mixed { return $this->data["{$moduleKey}/{$key}@{$userId}"] ?? null; }
            public function setForUser(string $moduleKey, string $key, mixed $value, string $userId): void { $this->data["{$moduleKey}/{$key}@{$userId}"] = $value; }
            public function claim(string $moduleKey, string $key, mixed $expected, mixed $next): bool { return false; }
            /** @return array<string, mixed> */
            public function getAll(string $moduleKey): array { return []; }
            /** @return array<string, mixed> */
            public function getAllForUser(string $moduleKey, string $userId): array { return []; }
            public function removeForUser(string $moduleKey, string $key, string $userId): void { unset($this->data["{$moduleKey}/{$key}@{$userId}"]); }
            public function hasForUser(string $moduleKey, string $key, string $userId): bool { return isset($this->data["{$moduleKey}/{$key}@{$userId}"]); }
        });

        return $skin;
    }
}
