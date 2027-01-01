<?php

declare(strict_types=1);

namespace Semitexa\Os\Tests\Unit\Asset;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * features.assistant = false: the shell is its launcher, driven by clicks,
 * and asks nothing of the assistant routes (they answer 404 then).
 */
final class ShellWithoutAssistantTest extends TestCase
{
    private const SHELL_JS = __DIR__ . '/../../../src/Application/Static/js/shell.js';

    private function shell(): string
    {
        $source = file_get_contents(self::SHELL_JS);
        self::assertIsString($source);

        return $source;
    }

    /** The body of `async function <name>()` up to its first statement. */
    private function opening(string $function): string
    {
        $source = $this->shell();
        $at = strpos($source, 'async function ' . $function . '() {');
        self::assertNotFalse($at, $function . '() is gone');

        return substr($source, $at, 200);
    }

    #[Test]
    public function the_shell_reads_the_flag_and_keeps_the_assistant_when_it_is_absent(): void
    {
        self::assertStringContainsString('const ASSISTANT = HAS.assistant !== false;', $this->shell());
        self::assertStringContainsString("const HOME = ASSISTANT ? 'ambient' : 'focus';", $this->shell());
    }

    #[Test]
    public function the_shell_lands_on_the_launcher_and_never_goes_back_to_ambient_by_itself(): void
    {
        // Without an assistant both lines give HOME, whatever the history says; with one, desktop.spec.ts looks at where it lands.
        $source = $this->shell();
        self::assertStringContainsString("const LANDS = ASSISTANT && kept?.spoke !== boot.locale && ['focus', 'chill'].includes(kept?.mode) ? kept.mode : HOME;", $source);
        self::assertStringContainsString('mode: LANDS,', $source);
        // Only the intent queue (fed by the intent bar, absent without the
        // assistant) may still say ambient; every entry, reload and jump goes
        // through HOME.
        $ambient = preg_match_all("/S\\.mode\\s*=\\s*'ambient'/", $source, $m, PREG_OFFSET_CAPTURE);
        // verify:accept-test-change the workspace an intent asks for is opened by processQueue() through a function of its own: two places, both held
        self::assertSame(2, $ambient, 'a new jump to Ambient must go through HOME');
        $body = static function (string $declaration, string $end = "\n        }\n") use ($source): array {
            $from = strpos($source, $declaration);
            self::assertNotFalse($from, $declaration);
            $to = strpos($source, $end, $from);
            self::assertNotFalse($to, $declaration);

            return [$from, $to];
        };
        foreach (['function enterWorkspaceFocused(', 'async function processQueue('] as $i => $declaration) {
            [$from, $to] = $body($declaration);
            self::assertGreaterThan($from, $m[0][$i][1], $declaration);
            self::assertLessThan($to, $m[0][$i][1], $declaration);
        }
        self::assertSame(2, preg_match_all('/enterWorkspaceFocused\(/', $source, $calls, PREG_OFFSET_CAPTURE), 'declared, and called once');
        // verify:accept-test-change the second half of a skill waits until nothing is asked any more: it is kept with the message that is being answered, and each way such a message ends does it
        [$from, $to] = $body('const HALF_HERE = {', "\n        };\n");
        self::assertGreaterThan($from, $calls[0][1][1], 'by finish()');
        self::assertLessThan($to, $calls[0][1][1], 'by finish()');
        // An answer, one that was found in the conversation, and the three buttons that end a question without one.
        self::assertSame([5, 5], [preg_match_all('/\bfinish\(/', $source), preg_match_all('/\bfinish\(S\.run\.later\)/', $source)], 'of a message alone');
        self::assertSame(1, preg_match_all('/S\.run\.later = /', $source));
        self::assertSame(2, preg_match_all('/\bkeepForLater\(/', $source, $kept, PREG_OFFSET_CAPTURE), 'from an answer, or from the conversation where the answer was lost');
        foreach (['function answeredMeanwhile(', 'async function settle('] as $i => $declaration) {
            [$from, $to] = $body($declaration);
            self::assertGreaterThan($from, $kept[0][$i][1], $declaration);
            self::assertLessThan($to, $kept[0][$i][1], $declaration);
        }
        self::assertSame(3, preg_match_all('/\bsettle\(/', $source, $settles, PREG_OFFSET_CAPTURE), 'declared, and called twice');
        foreach (['async function processQueue(' => 0, 'async function approve(' => 2] as $declaration => $i) {
            [$from, $to] = $body($declaration);
            self::assertGreaterThan($from, $settles[0][$i][1], $declaration);
            self::assertLessThan($to, $settles[0][$i][1], $declaration);
        }
    }

    #[Test]
    public function no_mode_switch_and_no_chat_dock_without_the_assistant(): void
    {
        $source = $this->shell();
        self::assertStringContainsString("const modes = ASSISTANT ? ['ambient','focus','chill'] : [];", $source);
        self::assertStringContainsString("(modes.length ? '<div class=\"os-modeswitch\">'", $source);
        self::assertStringContainsString("(ASSISTANT && S.chatDock === 'collapsed' ? chatDockHTML() : '')", $source);
        self::assertStringContainsString("if (act === 'mode') { if (!ASSISTANT) return;", $source);
        self::assertStringContainsString("'<div class=\"os-xray__meters\">' + (ASSISTANT ? ", $source, 'no provider meter');
    }

    #[Test]
    public function nothing_asks_the_assistant_routes(): void
    {
        self::assertStringContainsString('if (!ASSISTANT) return;', $this->opening('refreshSuggestions'));
        self::assertStringContainsString('if (!ASSISTANT) return;', $this->opening('refreshHistory'));
        self::assertStringContainsString('if (!ASSISTANT) return;', $this->opening('pollProactive'));
    }

    #[Test]
    public function the_empty_launcher_does_not_tell_people_to_ask_an_assistant_that_is_not_there(): void
    {
        $source = $this->shell();
        self::assertStringContainsString("HAS_WEB_APPS && ASSISTANT ? '<div class=\"os-home__hint\">' + t('ask_open_prefix'", $source);
        self::assertStringContainsString('const emptyLauncher = HAS_WEB_APPS && ASSISTANT', $source);
    }
}
