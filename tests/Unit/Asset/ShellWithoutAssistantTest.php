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
        $source = $this->shell();
        self::assertStringContainsString('mode: HOME,', $source);
        // No greeting to an assistant that is not there: straight to the launcher.
        self::assertStringContainsString("screen: (RESUMED || !ASSISTANT) ? 'os' : 'awakening'", $source);
        // Only the intent queue (fed by the intent bar, absent without the
        // assistant) may still say ambient; every entry, reload and jump goes
        // through HOME.
        $ambient = preg_match_all("/S\\.mode\\s*=\\s*'ambient'/", $source, $m, PREG_OFFSET_CAPTURE);
        self::assertSame(1, $ambient, 'a new jump to Ambient must go through HOME');
        $queue = strpos($source, 'async function processQueue(');
        self::assertNotFalse($queue);
        $next = strpos($source, "\n        function ", $queue + 10);
        self::assertGreaterThan($queue, $m[0][0][1], 'the one Ambient jump left is in processQueue()');
        self::assertLessThan($next === false ? PHP_INT_MAX : $next, $m[0][0][1], 'the one Ambient jump left is in processQueue()');
    }

    #[Test]
    public function no_mode_switch_and_no_chat_dock_without_the_assistant(): void
    {
        $source = $this->shell();
        self::assertStringContainsString("const modes = ASSISTANT ? ['ambient','focus','chill'] : [];", $source);
        self::assertStringContainsString("(modes.length ? '<div class=\"os-modeswitch\">'", $source);
        self::assertStringContainsString("(ASSISTANT ? chatDockHTML() : '')", $source);
        self::assertStringContainsString("if (act === 'mode') { if (!ASSISTANT) return;", $source);
        self::assertStringContainsString("'<div class=\"os-xray__meters\">' + (ASSISTANT ? ", $source, 'no provider meter');
    }

    #[Test]
    public function nothing_asks_the_assistant_routes(): void
    {
        self::assertStringContainsString('if (!ASSISTANT) return;', $this->opening('refreshSuggestions'));
        self::assertStringContainsString('if (!ASSISTANT) return;', $this->opening('refreshHistory'));
        self::assertStringContainsString('if (!ASSISTANT || ', $this->opening('pollProactive'));
    }

    #[Test]
    public function the_empty_launcher_does_not_tell_people_to_ask_an_assistant_that_is_not_there(): void
    {
        $source = $this->shell();
        self::assertStringContainsString("HAS_WEB_APPS && ASSISTANT ? t('ask_open_prefix'", $source);
        self::assertStringContainsString('const emptyLauncher = HAS_WEB_APPS && ASSISTANT', $source);
    }
}
