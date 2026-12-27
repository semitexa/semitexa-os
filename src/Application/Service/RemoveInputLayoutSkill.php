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
 * Disable an enabled keyboard layout ("прибери польську розкладку", "remove
 * the French layout"). The pass-through English layout is the safety fallback
 * and stays — {@see InputLayoutStore::remove()} refuses it. Reversible via
 * add-input-layout, so no confirmation gate.
 */
#[AsTool(
    name: 'remove-input-layout',
    summary: 'Disable a keyboard input layout from the OS layout switcher.',
    useWhen: 'The user wants a keyboard layout removed from the switcher — e.g. "прибери німецьку розкладку", "remove the Polish layout", "видали французьку клавіатуру". Put the language (name or two-letter code) in the `language` argument.',
    avoidWhen: 'The user wants to switch the active layout (topbar switcher / hotkey) or change the OS language (set-locale).',
    destructive: false,
    confirmation: ToolConfirmation::Never,
    exposeArguments: ['language'],
    argumentHints: [
        'language' => 'Language of the layout to remove: a name ("німецька", "German") or a two-letter code (uk|de|fr|es|pl).',
    ],
    surfaces: ['web'],
)]
final class RemoveInputLayoutSkill implements ToolInterface
{
    /** Tenant-aware via container injection (SkillLoopRunner's DI resolver). */
    #[InjectAsReadonly]
    protected InputLayoutStore $store;

    #[InjectAsReadonly]
    protected InputLayoutCatalog $catalog;

    public function call(array $arguments, ToolCall $call): ToolResult
    {
        return ToolResult::text($this->invoke($arguments));
    }

    /** @param array<string, mixed> $arguments */
    public function invoke(array $arguments): string
    {
        $raw = (string) ($arguments['language'] ?? '');
        $code = $this->catalog()->resolve($raw);
        if ($code === null) {
            return OsReplies::say('layout.remove', ['layouts' => $this->enabledLabels()], 'Which layout should I remove? Currently enabled: {{layouts}}.');
        }

        if (!in_array($code, $this->store()->enabledCodes(), true)) {
            return OsReplies::say('layout.not-enabled', ['layouts' => $this->enabledLabels()], 'That layout is not enabled. Currently enabled: {{layouts}}.');
        }

        $label = (string) ($this->catalog()->get($code)['label'] ?? $code);

        try {
            $this->store()->remove($code);
        } catch (\InvalidArgumentException) { // the one refusal there is: the layout to fall back to
            return OsReplies::say('layout.stays', ['layout' => $label], 'The {{layout}} layout stays: it is what the keyboard falls back to.');
        }

        return OsReplies::say('layout.removed', ['layout' => $label], 'Done — removed the {{layout}} layout.');
    }

    private function enabledLabels(): string
    {
        $labels = [];
        foreach ($this->store()->enabledCodes() as $code) {
            $labels[] = (string) ($this->catalog()->get($code)['label'] ?? $code);
        }

        return implode(', ', $labels);
    }

    private function store(): InputLayoutStore
    {
        return isset($this->store) ? $this->store : new InputLayoutStore();
    }

    private function catalog(): InputLayoutCatalog
    {
        return isset($this->catalog) ? $this->catalog : new InputLayoutCatalog();
    }
}
