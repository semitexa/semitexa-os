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
 * Switch the OS language by talking to it ("перейди на українську",
 * "switch to English"). The planner extracts the target into the `locale`
 * argument; this skill persists it via {@see OsPreferences} when it is one of
 * {@see OsLanguages::available()} — the shell re-renders its strings on the next
 * preferences poll and the assistant replies in the new language from the next
 * turn. A console with one language is not offered the skill ({@see OsConsoleAccess}).
 */
#[AsTool(
    name: 'set-locale',
    summary: 'Switch the OS interface and assistant language.',
    useWhen: 'The user wants the OS or the assistant to speak another language — e.g. "перейди на українську", "switch to English" — or asks which languages it speaks. Put the target in the `locale` argument as a two-letter code or the language name; leave it empty to be told which languages this site has. Never promise a language yourself.',
    avoidWhen: 'The user asks to TRANSLATE a specific text (answer directly), or to change voice/tone rather than language.',
    destructive: false,
    confirmation: ToolConfirmation::Never,
    exposeArguments: ['locale'],
    argumentHints: [
        'locale' => 'Two-letter language code, or a language name like "українська"/"English". Empty: list the languages of this site.',
    ],
    surfaces: ['web'],
)]
final class SetLocaleSkill implements ToolInterface
{
    /** Tenant-aware via container injection (SkillLoopRunner's DI resolver). */
    #[InjectAsReadonly]
    protected OsPreferences $prefs;

    public function call(array $arguments, ToolCall $call): ToolResult
    {
        return ToolResult::text($this->invoke($arguments));
    }

    /** @param array<string, mixed> $arguments */
    public function invoke(array $arguments): string
    {
        $asked = is_string($arguments['locale'] ?? null) ? trim($arguments['locale']) : '';
        $here = OsLanguages::available();
        if (count($here) < 2) {
            return OsReplies::say('locale.only', ['languages' => OsLanguages::names()], 'This console speaks only {{languages}}.');
        }
        if ($asked === '') {
            return OsReplies::say('locale.ask', ['languages' => OsLanguages::names()], 'Which language would you like: {{languages}}?');
        }
        $locale = OsLanguages::match($asked);
        if ($locale === null) {
            return OsReplies::say('locale.unavailable', ['languages' => OsLanguages::names()], 'That language is not available here. I can speak: {{languages}}.');
        }
        $refused = $this->prefs()->refusalOf(locale: $locale);
        if ($refused !== null) {
            return $refused;
        }
        $this->prefs()->setLocale($locale);

        // Read after the switch, so it is already said in the new language.
        return OsReplies::say('locale.done', ['language' => OsLanguages::name($locale)], 'Done — switched to {{language}}.');
    }

    private function prefs(): OsPreferences
    {
        return isset($this->prefs) ? $this->prefs : new OsPreferences();
    }
}
