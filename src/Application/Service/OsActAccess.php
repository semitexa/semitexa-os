<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Service;

use Semitexa\Api\Domain\Contract\ActAccessInterface;
use Semitexa\Core\Attribute\AsService;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Attribute\SatisfiesServiceContract;
use Semitexa\Platform\User\Application\Service\ActingAsUser;

/** What the API asks about a token issued while an owner acts as a user: platform-user keeps the acts. */
#[AsService]
#[SatisfiesServiceContract(of: ActAccessInterface::class)]
final class OsActAccess implements ActAccessInterface
{
    #[InjectAsReadonly]
    protected ActingAsUser $acts;

    public function admit(string $actId, string $accountId, string $tenantId, string $action, \DateTimeImmutable $now): bool
    {
        $act = $this->acts->checkId($actId, $now)->act;
        if ($act === null || $act->targetId !== $accountId || $act->tenantId !== $tenantId) {
            return false;
        }
        $this->acts->record($actId, $action, $now);

        return true;
    }
}
