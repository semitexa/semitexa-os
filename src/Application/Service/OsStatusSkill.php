<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Service;

use Semitexa\Assistant\Domain\Model\SkillEntry;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Assistant\Application\Service\TenantSkillScope;
use Semitexa\Core\Tool\AsTool;
use Semitexa\Core\Tool\ToolConfirmation;
use Semitexa\Core\Tool\ToolArgumentPolicy;
use Semitexa\Core\Tool\ToolInterface;
use Semitexa\Core\Tool\ToolCall;
use Semitexa\Core\Tool\ToolResult;

/**
 * The first non-command Semitexa OS skill: a read-only status report that runs
 * on the `web` channel with no `#[AsCommand]` behind it — proving the lifted
 * console-only constraint (concept §9.1). Reports live facts from the Skill
 * Registry; safe and reversible, so it executes without confirmation.
 *
 * The count is the caller's: the skills their scope owns on the console's
 * channels, less what their role is refused. It counted the whole install's
 * registry, so a site's admin read how many skills other sites and the
 * operator have.
 */
#[AsTool(
    name: 'os:status',
    summary: 'Report live Semitexa OS status — registered skills and runtime time.',
    useWhen: 'The user asks about OS status, how many skills exist, or what is running.',
    destructive: false,
    confirmation: ToolConfirmation::Never,
    argumentPolicy: ToolArgumentPolicy::None,
    surfaces: ['web'],
)]
final class OsStatusSkill implements ToolInterface
{
    #[InjectAsReadonly]
    protected OsSkillScope $scope;

    #[InjectAsReadonly]
    protected TenantSkillScope $scopes;

    #[InjectAsReadonly]
    protected OsConsoleAccess $access;

    public function call(array $arguments, ToolCall $call): ToolResult
    {
        return ToolResult::text($this->invoke($arguments));
    }

    /** @param array<string, mixed> $arguments */
    public function invoke(array $arguments): string
    {
        $skills = $this->skills();
        $webSkills = array_filter($skills, static fn (SkillEntry $s): bool => in_array('web', $s->channels, true));

        return implode("\n", [
            'Semitexa OS — live status',
            '─────────────────────────',
            'Skills registered : ' . count($skills),
            'Web-channel skills: ' . count($webSkills),
            'Time (UTC)        : ' . gmdate('Y-m-d H:i:s'),
            'Channel           : web (invocable, no console command)',
        ]);
    }

    /**
     * What the shell lists and the runner runs for this person; nothing when
     * nobody is signed in.
     *
     * @return list<SkillEntry>
     */
    private function skills(): array
    {
        $scope = isset($this->scope) ? $this->scope->forCurrentRequest() : null;
        if ($scope === null || !isset($this->scopes)) {
            return [];
        }

        $manifest = $this->scopes->manifestFor($scope, SkillLoopRunner::OS_CHANNELS);

        return (isset($this->access) ? $this->access->narrow($manifest) : $manifest)->skills();
    }
}
