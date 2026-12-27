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
 * Record the user's own name by talking to the OS ("my name is Alex", "call me
 * Sam"). The counterpart to {@see RenameAssistantSkill}: that renames the
 * assistant, this records what to call the user. Persisted via
 * {@see OsPreferences}; used by the greeting instead of the onboarding ask.
 */
#[AsTool(
    name: 'set-user-name',
    summary: "Record the user's own name — what the assistant should call them.",
    useWhen: 'The user tells you their name or how to address them (e.g. "my name is Alex", "call me Sam", "мене звати Тарас"). Put the name in the `name` argument.',
    avoidWhen: 'The user is renaming YOU (the assistant) — use rename-assistant for that.',
    destructive: false,
    confirmation: ToolConfirmation::Never,
    exposeArguments: ['name'],
    argumentHints: [
        'name' => 'The user\'s name only (e.g. "Тарас") — a name, not a sentence.',
    ],
    surfaces: ['web'],
)]
final class SetUserNameSkill implements ToolInterface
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
            return OsReplies::say('name.ask', [], 'What would you like me to call you?');
        }

        $prefs = $this->prefs()->setUserName($name);

        return OsReplies::say('name.done', ['name' => $prefs['user_name']], 'Nice to meet you, {{name}}.');
    }

    private function prefs(): OsPreferences
    {
        return isset($this->prefs) ? $this->prefs : new OsPreferences();
    }
}
