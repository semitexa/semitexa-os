<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Service;

use Semitexa\Assistant\Domain\Enum\AiConfirmationMode;
use Semitexa\Assistant\Domain\Model\SkillEntry;

/**
 * When the assistant waits for a yes before it runs a skill.
 *
 * What the person asked for in their own words may run at once where the skill says so. Once something has run, the
 * model goes on from what that returned: a letter, a page, a list anybody may have written. So from there every skill
 * that changes something waits for the person, whatever it says of itself.
 */
final class StepConsent
{
    /** @param bool $afterAnother whether something has run already, or is to run before it, for the same message */
    public static function asks(SkillEntry $skill, bool $afterAnother): bool
    {
        $changes = self::changes($skill);

        return match ($skill->confirmation) {
            AiConfirmationMode::Always => true,
            AiConfirmationMode::WhenMutating => $changes,
            AiConfirmationMode::Never => $changes && $afterAnother,
        };
    }

    /** Whether it changes something, as far as is known: one that says nothing of itself, or is not there any more, does. */
    public static function changes(?SkillEntry $skill): bool
    {
        return !($skill->hints['readOnly'] ?? false);
    }

    /** @param non-empty-list<SkillEntry> $skills */
    public static function question(array $skills): string
    {
        return OsReplies::say('step.may-i', ['what' => implode(', ', array_map(OsSkillText::title(...), $skills))], 'May I do this: {{what}}?');
    }
}
