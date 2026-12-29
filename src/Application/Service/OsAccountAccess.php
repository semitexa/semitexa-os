<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Service;

use Semitexa\Api\Domain\Contract\AccountAccessInterface;
use Semitexa\Api\Domain\Contract\TokenAccountAccessInterface;
use Semitexa\Core\Attribute\AsService;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Attribute\SatisfiesServiceContract;
use Semitexa\Platform\User\Domain\Contract\PlatformUserRepositoryInterface;
use Semitexa\Platform\User\Domain\Model\PlatformUser;

/**
 * What the API asks about the account of a token. The console makes tokens for the accounts of platform-user; a site with
 * a customer sign-in of its own binds UserProviderInterface to its customers, and none of these was found there.
 */
#[AsService]
#[SatisfiesServiceContract(of: AccountAccessInterface::class)]
final class OsAccountAccess implements TokenAccountAccessInterface
{
    #[InjectAsReadonly]
    protected PlatformUserRepositoryInterface $users;

    public function mayAct(string $accountId, string $tenantId): ?bool
    {
        $account = $this->account($accountId);

        return $account === null ? null : $account->getStatus()->canAuthenticate() && $account->getTenantId() === $tenantId;
    }

    /** In whole seconds: a token of the very second in which all were ended may have been made after it, and its account keeps no more. */
    public function mayActByToken(string $accountId, string $tenantId, \DateTimeImmutable $madeAt): ?bool
    {
        $account = $this->account($accountId);
        $from = $account?->getTokensCountFrom()?->getTimestamp() ?? PHP_INT_MIN;

        return $account === null ? null : $account->getStatus()->canAuthenticate() && $account->getTenantId() === $tenantId && $madeAt->getTimestamp() >= $from;
    }

    private function account(string $id): ?PlatformUser
    {
        // An application numbers its own accounts as it likes, and the repository throws at an id that is no uuid.
        return preg_match('/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/iD', $id) === 1 ? $this->users->findById($id) : null;
    }
}
