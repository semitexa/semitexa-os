<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Service;

use Semitexa\Assistant\Application\Service\TenantSkillScope;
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
        $scope = $this->skillScope->forSession($session);
        if ($scope === null) {
            return [];
        }
        $names = [];
        foreach ($this->access->narrow($this->skills->manifestFor($scope, SkillLoopRunner::OS_CHANNELS))->skills() as $skill) {
            if ($skill->isUi()) {
                $names[] = $skill->name;
            }
        }
        $names = array_values(array_unique($names));
        sort($names);

        return $names;
    }
}
