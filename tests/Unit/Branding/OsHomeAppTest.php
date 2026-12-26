<?php

declare(strict_types=1);

namespace Semitexa\Os\Tests\Unit\Branding;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Core\Session\SessionInterface;
use Semitexa\Os\Application\Handler\PayloadHandler\HomeAppUpdateHandler;
use Semitexa\Os\Application\Payload\Request\HomeAppUpdatePayload;
use Semitexa\Os\Application\Resource\Response\OsShellResource;
use Semitexa\Os\Application\Service\OsHomeApp;
use Semitexa\Os\Application\Service\OsUiApps;
use Semitexa\Platform\Settings\Domain\Contract\SettingsStoreInterface;

/**
 * tk-osbase-product-branding, scenario 2: when a site sets a home app and a member arrives
 * with nothing open, that app opens; never one the member's own list does not hold.
 */
final class OsHomeAppTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $stored = [];

    #[Test]
    public function the_home_app_is_offered_only_to_whoever_holds_it(): void
    {
        $home = $this->home();
        self::assertNull($home->for(['Notes', 'Calendar']), 'none chosen');

        $home->choose('Notes');
        self::assertSame('Notes', $home->chosen());
        self::assertSame('Notes', $home->for(['Calendar', 'Notes']), 'a member whose list holds it');
        self::assertNull($home->for(['Calendar']), 'never an app this person cannot open');
        self::assertNull($home->for([]));

        $home->choose('');
        self::assertSame('', $home->chosen());
        self::assertSame([], $this->stored);
        self::assertNull((new OsHomeApp())->for(['Notes']), 'built by hand: no store, no home app');
    }

    #[Test]
    public function a_name_that_is_no_app_is_refused_and_a_stored_one_is_not_trusted(): void
    {
        $home = $this->home();
        foreach (["Notes\n", '<script>', '', str_repeat('a', 101)] as $bad) {
            if ($bad === '') {
                continue;
            }
            try {
                $home->choose($bad);
                self::fail('kept ' . json_encode($bad));
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        self::assertSame([], $this->stored);

        $this->stored['os.home.app'] = '<img src=x>';
        self::assertSame('', $home->chosen(), 'a row written around the setter is not an app');
    }

    #[Test]
    public function the_owner_chooses_only_an_app_they_can_open(): void
    {
        $handler = new HomeAppUpdateHandler();
        (new \ReflectionProperty(HomeAppUpdateHandler::class, 'homeApp'))->setValue($handler, $this->home());
        (new \ReflectionProperty(HomeAppUpdateHandler::class, 'apps'))->setValue($handler, new class extends OsUiApps {
            public function for(?SessionInterface $session): array { return ['Calendar', 'Notes']; }
        });

        self::assertSame([422, ['ok' => false, 'error' => 'There is no app of that name here.', 'app' => '']], self::send($handler, 'Terminal'));
        self::assertSame([], $this->stored);
        self::assertSame([200, ['ok' => true, 'app' => 'Notes']], self::send($handler, ' Notes '));
        self::assertSame([200, ['ok' => true, 'app' => '']], self::send($handler, ''));
    }

    #[Test]
    public function the_shell_opens_it_on_arrival_with_nothing_open(): void
    {
        self::assertSame('Notes', (new OsShellResource())->withHomeApp('Notes')->getRenderContext()['homeApp']);
        self::assertSame('', (new OsShellResource())->withHomeApp(null)->getRenderContext()['homeApp']);

        $twig = (string) file_get_contents(__DIR__ . '/../../../src/Application/View/templates/shell.html.twig');
        self::assertStringContainsString("homeApp: homeApp|default('') }|json_encode|raw", $twig, 'carried into the boot payload');

        $shell = (string) file_get_contents(__DIR__ . '/../../../src/Application/Static/js/shell.js');
        self::assertStringContainsString("bridgeProbed.then(fetchDialogs).then(openHomeApp).then(render)", $shell, 'after the bridge probe and the open windows are known');
        self::assertStringContainsString("async function fetchDialogs() {\n            await bridgeProbed;", $shell, 'an app opened from the launcher waits for the same answer');
        self::assertStringContainsString("if (!home || S.dialogsOpen !== 0 || !(boot.skills || []).some(s => s.is_ui && s.name === home)) return;", $shell, 'counted before OS mode diverts windows out of S.dialogs');
        self::assertStringContainsString("S.dialogsOpen = Math.max(S.dialogsOpen || 0, S.dialogs.length);\n", $shell, 'never lowered by a later answer');
        self::assertStringContainsString('const divert = S.dialogs.filter(', $shell);
        self::assertLessThan(strpos($shell, 'const divert = S.dialogs.filter('), strpos($shell, 'S.dialogsOpen = Math.max('), 'counted before the diversion empties it');
        // verify:accept-test-change the web apps come with any arrival now, so that every way into Focus finds them, not this one alone
        self::assertStringContainsString("if (S.mode !== 'chill') S.mode = 'focus';\n            await openDialog(home);", $shell, 'its window is seen');
        self::assertSame(1, substr_count($shell, 'arrive(); fetchWebApps().then(render);'), 'one way in, and Focus has its web apps');
        self::assertStringContainsString("if (arrived) return;", $shell, 'once per arrival');

        $handler = (string) file_get_contents(__DIR__ . '/../../../src/Application/Handler/PayloadHandler/OsShellHandler.php');
        self::assertStringContainsString('$this->homeApp->for(array_values(array_map(', $handler, 'asked with this person\'s own UI apps');
    }

    /** @return array{int, mixed} */
    private static function send(HomeAppUpdateHandler $handler, string $app): array
    {
        $payload = new HomeAppUpdatePayload();
        $payload->setApp($app);
        self::assertSame([], $payload->validate());
        $answer = $handler->handle($payload, new ResourceResponse());

        return [$answer->getStatusCode(), json_decode((string) $answer->getContent(), true)];
    }

    private function home(): OsHomeApp
    {
        $home = new OsHomeApp();
        $stored = &$this->stored;
        (new \ReflectionProperty(OsHomeApp::class, 'settings'))->setValue($home, new class ($stored) implements SettingsStoreInterface {
            /** @param array<string, mixed> $stored */
            public function __construct(private array &$stored) {}
            public function get(string $moduleKey, string $key): mixed { return $this->stored[$moduleKey . '.' . $key] ?? null; }
            public function set(string $moduleKey, string $key, mixed $value): void { $this->stored[$moduleKey . '.' . $key] = $value; }
            public function remove(string $moduleKey, string $key): void { unset($this->stored[$moduleKey . '.' . $key]); }
            public function has(string $moduleKey, string $key): bool { return isset($this->stored[$moduleKey . '.' . $key]); }
            public function getForUser(string $moduleKey, string $key, string $userId): mixed { return null; }
            public function setForUser(string $moduleKey, string $key, mixed $value, string $userId): void {}
            public function claim(string $moduleKey, string $key, mixed $expected, mixed $next): bool { return false; }
            /** @return array<string, mixed> */
            public function getAll(string $moduleKey): array { return []; }
            /** @return array<string, mixed> */
            public function getAllForUser(string $moduleKey, string $userId): array { return []; }
            public function removeForUser(string $moduleKey, string $key, string $userId): void {}
            public function hasForUser(string $moduleKey, string $key, string $userId): bool { return false; }
        });

        return $home;
    }
}
