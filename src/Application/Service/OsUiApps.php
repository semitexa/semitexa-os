<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Service;

use Semitexa\Assistant\Application\Service\TenantSkillScope;
use Semitexa\Assistant\Domain\Model\SkillEntry;
use Semitexa\Core\Attribute\AsService;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Session\SessionInterface;

/**
 * The names of the windowed apps a session's own list holds: the same manifest the shell's
 * launcher shows (scoped to the site, narrowed to the console's surfaces and to this person),
 * so a choice offered from it is one the shell can open.
 */
#[AsService]
class OsUiApps
{
    #[InjectAsReadonly]
    protected OsSkillScope $skillScope;

    #[InjectAsReadonly]
    protected TenantSkillScope $skills;

    #[InjectAsReadonly]
    protected OsConsoleAccess $access;

    /** @return list<string> sorted */
    public function for(?SessionInterface $session): array
    {
        $names = array_values(array_unique(array_map(static fn (SkillEntry $skill): string => $skill->name, $this->windowed($session))));
        sort($names);

        return $names;
    }

    /**
     * The same apps, each with what its tile and its window are called here: for a list a person reads.
     *
     * @return array<string, string> name => title, in the order of the titles
     */
    public function titled(?SessionInterface $session): array
    {
        $titles = [];
        foreach ($this->windowed($session) as $skill) {
            $titles[$skill->name] = OsSkillText::title($skill);
        }

        return OsWords::sorted($titles);
    }

    /** @return list<SkillEntry> */
    private function windowed(?SessionInterface $session): array
    {
        $scope = $this->skillScope->forSession($session);
        if ($scope === null) {
            return [];
        }
        $listed = $this->access->narrow($this->skills->manifestFor($scope, SkillLoopRunner::OS_CHANNELS))->skills();

        return array_values(array_filter($listed, static fn (SkillEntry $skill): bool => $skill->isUi()));
    }
}
