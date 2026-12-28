<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Service;

use Semitexa\Api\Domain\Contract\AccountAccessInterface;
use Semitexa\Core\Attribute\AsService;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Attribute\SatisfiesServiceContract;
use Semitexa\Platform\User\Domain\Contract\PlatformUserRepositoryInterface;

/**
 * What the API asks about the account of a token. The console makes tokens for the accounts of platform-user; a site with
 * a customer sign-in of its own binds UserProviderInterface to its customers, and none of these was found there.
 */
#[AsService]
#[SatisfiesServiceContract(of: AccountAccessInterface::class)]
final class OsAccountAccess implements AccountAccessInterface
{
    #[InjectAsReadonly]
    protected PlatformUserRepositoryInterface $users;

    public function mayAct(string $accountId, string $tenantId): ?bool
    {
        // An application numbers its own accounts as it likes, and the repository throws at an id that is no uuid.
        $isUuid = preg_match('/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/iD', $accountId) === 1;
        $account = $isUuid ? $this->users->findById($accountId) : null;

        return $account === null ? null : $account->getStatus()->canAuthenticate() && $account->getTenantId() === $tenantId;
    }
}
