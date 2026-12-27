<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Service;

use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Tool\AsTool;
use Semitexa\Core\Tool\ToolConfirmation;
use Semitexa\Core\Tool\ToolInterface;
use Semitexa\Core\Tool\ToolCall;
use Semitexa\Core\Tool\ToolResult;

/**
 * Rename the assistant by talking to the OS — the intent-first way to change
 * what you call it ("call yourself Jarvis", "your name is Aria"). The planner
 * extracts the new name into the `name` argument; this skill persists it via
 * {@see OsPreferences}. Low-risk and reversible, so it runs without a gate.
 *
 * `name` is exposed but not required: if the planner doesn't catch a name we
 * ask back rather than fail, keeping the loop conversational.
 */
#[AsTool(
    name: 'rename-assistant',
    summary: 'Rename the assistant — change the name the user calls you by.',
    useWhen: 'The user asks to rename you or change your name (e.g. "call yourself Jarvis", "your name is Aria", "зміни своє імʼя на Джарвіс"). Put the requested new name in the `name` argument.',
    avoidWhen: 'The user is naming something else — a file, a note, a person — not you.',
    destructive: false,
    confirmation: ToolConfirmation::Never,
    exposeArguments: ['name'],
    argumentHints: [
        'name' => 'The new assistant name only (e.g. "Jarvis") — a name, not a sentence.',
    ],
    surfaces: ['web'],
)]
final class RenameAssistantSkill implements ToolInterface
{
    #[InjectAsReadonly]
    protected OsPreferences $prefs;

    public function call(array $arguments, ToolCall $call): ToolResult
    {
        return ToolResult::text($this->invoke($arguments));
    }

    /** @param array<string, mixed> $arguments */
    public function invoke(array $arguments): string
    {
        $name = trim((string) ($arguments['name'] ?? ''));
        if ($name === '') {
            return OsReplies::say('assistant.ask', [], 'I didn\'t catch a new name — what would you like to call me?');
        }

        $prefs = $this->prefs()->setAssistantName($name);

        return OsReplies::say('assistant.done', ['name' => $prefs['assistant_name']], 'Done — you can call me {{name}} from now on.');
    }

    private function prefs(): OsPreferences
    {
        return isset($this->prefs) ? $this->prefs : new OsPreferences();
    }
}
