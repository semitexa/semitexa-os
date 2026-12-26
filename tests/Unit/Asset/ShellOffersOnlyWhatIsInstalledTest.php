<?php

declare(strict_types=1);

namespace Semitexa\Os\Tests\Unit\Asset;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Llm\Application\Service\Failover\FailoverProvider;
use Semitexa\Llm\Application\Service\Failover\LlmProviderHealth;
use Semitexa\Llm\Domain\Contract\LlmProviderInterface;
use Semitexa\Os\Application\Handler\PayloadHandler\OsShellHandler;
use Semitexa\Testing\Traits\BuildsContainerManagedObjects;

/**
 * The shell ships in semitexa/os and offers things that live elsewhere.
 *
 * semitexa/webapps is neither a dependency of this package nor part of
 * ultimate, so a normal install does not serve /os/webapps. The shell polled it
 * anyway, swallowed the 404 in an empty catch, and still told the person to ask
 * the assistant to open a site — an invitation to a capability that was not
 * there.
 */
final class ShellOffersOnlyWhatIsInstalledTest extends TestCase
{
    use BuildsContainerManagedObjects;

    private const SHELL_JS = __DIR__ . '/../../../src/Application/Static/js/shell.js';

    private function shell(): string
    {
        $source = file_get_contents(self::SHELL_JS);
        self::assertIsString($source);
        self::assertNotSame('', $source);

        return $source;
    }

    #[Test]
    public function the_boot_payload_reports_which_optional_packages_are_here(): void
    {
        $handler = $this->createWithDependencies(OsShellHandler::class, [
            'admins' => $this->createWithDependencies(\Semitexa\Os\Application\Service\OsAdminSession::class),
        ]);

        $features = (new \ReflectionMethod(OsShellHandler::class, 'features'))->invoke($handler, null);

        $this->assertArrayHasKey('webApps', $features);
        $this->assertArrayHasKey('operator', $features);
        // No session, so nobody is an operator — the shell must not open an
        // observability surface to whoever happens to load the page.
        $this->assertFalse($features['operator']);
        // This workspace HAS semitexa/webapps installed, so the probe must say
        // so — a probe that always answered false would gate the feature off
        // everywhere and look like it worked.
        $this->assertTrue($features['webApps']);
    }

    #[Test]
    public function the_probe_asks_about_a_class_that_really_exists(): void
    {
        $const = (new \ReflectionClass(OsShellHandler::class))->getConstant('WEB_APPS_PAYLOAD');

        $this->assertIsString($const);
        $this->assertTrue(
            class_exists($const),
            'the feature probe names a class nothing ships — it would report false forever',
        );
    }

    #[Test]
    public function the_template_carries_features_into_the_boot_payload(): void
    {
        // A flag the server computes and the template drops is a flag the shell
        // never sees, and the gate would silently close every feature.
        $twig = file_get_contents(__DIR__ . '/../../../src/Application/View/templates/shell.html.twig');
        $this->assertIsString($twig);
        $this->assertStringContainsString('features: features|default({})', $twig);
    }

    #[Test]
    public function every_web_apps_call_is_gated_on_the_feature(): void
    {
        $shell = $this->shell();

        $this->assertStringContainsString('const HAS_WEB_APPS = HAS.webApps === true;', $shell);

        // The fetch and both actions. Missing one leaves a dead control on an
        // install that cannot serve it.
        $this->assertSame(
            3,
            substr_count($shell, 'if (!HAS_WEB_APPS) return;'),
            'fetchWebApps, openWebApp and removeWebApp must each refuse when the package is absent',
        );
    }

    #[Test]
    public function the_empty_launcher_stops_inviting_what_cannot_be_done(): void
    {
        $shell = $this->shell();

        // The invitation to add a site survives only behind the flag.
        $this->assertMatchesRegularExpression(
            // (and, since SEMITEXA_OS_ASSISTANT, behind the assistant that would do it)
            '/HAS_WEB_APPS(\s*&&\s*ASSISTANT)?\s*\n?\s*\?\s*t\(.no_apps_yet_ask./',
            $shell,
        );
        $this->assertStringContainsString("t('no_apps_installed'", $shell);
    }

    #[Test]
    public function the_entry_screen_stops_claiming_a_voice_it_never_hears(): void
    {
        $shell = $this->shell();

        // Nothing here listens: no getUserMedia, no SpeechRecognition.
        // verify:accept-test-change the entry screen that said "waking" is gone, and with it the line that named it
        $this->assertStringNotContainsString("t('recognising_voice'", $shell);
        $this->assertStringNotContainsString('navigator.mediaDevices', $shell);
        $this->assertStringNotContainsString('new SpeechRecognition', $shell);
        // A microphone icon over a screen that does not listen is the same claim
        // in a different medium.
        $this->assertStringNotContainsString("ico('mic', 46)", $shell);
    }

    #[Test]
    public function locality_is_claimed_only_when_the_server_says_it_is_true(): void
    {
        // "Local LLM deployment" is a claim about where a person's words GO. It
        // was printed for remote Ollama and for Gemini too.
        $shell = $this->shell();

        $this->assertStringNotContainsString("t('local_llm_deployment'", $shell);
        $this->assertStringContainsString('boot.providerLocal ?', $shell);

        $handler = new \ReflectionMethod(\Semitexa\Os\Application\Handler\PayloadHandler\OsShellHandler::class, 'isLocal');
        $this->assertTrue($handler->invoke(null, 'http://127.0.0.1:11434'));
        $this->assertTrue($handler->invoke(null, 'http://localhost:11434'));
        $this->assertFalse($handler->invoke(null, 'http://95.216.199.200:11434'), 'a remote Ollama is not local');
        $this->assertFalse($handler->invoke(null, 'https://generativelanguage.googleapis.com/v1beta'), 'Gemini is not local');
    }

    /** With a reserve elsewhere a person's words may go there, wherever the model is that is asked first (review, os#102). */
    #[Test]
    public function a_reserve_elsewhere_ends_that_claim(): void
    {
        $at = function (string $address): LlmProviderInterface {
            $model = $this->createStub(LlmProviderInterface::class);
            $model->method('baseUrl')->willReturn($address);

            return $model;
        };
        [$here, $beside, $there] = [$at('http://127.0.0.1:11434'), $at('http://localhost:8080/v1'), $at('https://generativelanguage.googleapis.com/v1beta')];
        $claims = new \ReflectionMethod(OsShellHandler::class, 'answersHere');

        $this->assertSame([true, true, false, false], array_map(static fn (LlmProviderInterface $model): mixed => $claims->invoke(null, $model), [
            $here,
            new FailoverProvider([$here, $beside], new LlmProviderHealth()),
            new FailoverProvider([$here, $there], new LlmProviderHealth()),
            $there,
        ]));
        $handler = (string) file_get_contents((string) (new \ReflectionClass(OsShellHandler::class))->getFileName());
        $this->assertStringContainsString('$healthy, $provider !== null && self::answersHere($provider))', $handler);
    }

    #[Test]
    public function the_first_screen_shows_no_paths_and_no_internal_identifiers(): void
    {
        $shell = $this->shell();
        $this->assertNotSame('', $shell);

        // A filesystem path, shown to a museum employee.
        $this->assertStringNotContainsString('var/os/session', $shell);

        // The desktop comes first, and says nothing of the set-up behind it.
        $home = substr($shell, (int) strpos($shell, 'function focusHTML()'), 400);
        // verify:accept-test-change the snapshot screen these lines were about is gone; the desktop took its place
        $this->assertStringContainsString('launcherHTML()', $home);
        $this->assertStringNotContainsString('provider', $home);
        $this->assertStringNotContainsString("data-act=\"awaken\"", $shell);
    }

    #[Test]
    public function xray_is_the_operators_surface_and_the_panel_refuses_too(): void
    {
        $shell = $this->shell();

        $this->assertStringContainsString('const IS_OPERATOR = HAS.operator === true;', $shell);
        // A hidden toggle is not a gate.
        $this->assertStringContainsString('if (!IS_OPERATOR) return \'\';', $shell);
    }

    #[Test]
    public function the_leisure_chips_are_derived_from_what_is_installed(): void
    {
        $shell = $this->shell();

        // Four were hardcoded; three of them opened nothing without
        // semitexa/tictactoe, semitexa/music or semitexa/webapps.
        $this->assertStringContainsString("hasSkill('tic-tac-toe')", $shell);
        $this->assertStringContainsString("hasSkill('music')", $shell);
        $this->assertStringContainsString('if (HAS_WEB_APPS) offered.push', $shell);
        // Nothing installed renders nothing — not a lone "Surprise me" with
        // nothing to surprise anyone with.
        $this->assertStringContainsString('offered.length', $shell);
    }

    #[Test]
    public function both_catalogs_carry_the_new_line(): void
    {
        // verify:accept-test-change shell.snapshot_restored left the catalogs with its screen
        $dir = __DIR__ . '/../../../src/Application/View/locales/';
        foreach (['en', 'uk'] as $locale) {
            $catalog = json_decode((string) file_get_contents($dir . $locale . '.json'), true);
            foreach ([
                'shell.no_apps_installed',
                'shell.search_or_ask',
                'shell.open_windows',
                'shell.on_this_machine',
            ] as $key) {
                $this->assertArrayHasKey($key, $catalog, $locale . ' has no line for ' . $key);
            }
        }
    }
}
