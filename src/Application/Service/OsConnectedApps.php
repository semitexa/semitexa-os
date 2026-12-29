<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Service;

use Semitexa\Api\Application\Service\OAuth\OAuthTokens;
use Semitexa\Api\Domain\Contract\OAuthGrantRepositoryInterface;
use Semitexa\Api\Domain\Model\OAuthGrant;
use Semitexa\Core\Attribute\AsService;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Platform\User\Domain\Model\PlatformUser;

/**
 * The applications an account let work as itself ({@see OsAgentConnection}), as its Settings lists
 * and ends them. Only ever the account's own, and whether or not the site still lets new ones in:
 * a connection made before has to stay endable.
 */
#[AsService]
class OsConnectedApps
{
    #[InjectAsReadonly]
    protected OAuthGrantRepositoryInterface $grants;

    #[InjectAsReadonly]
    protected OAuthTokens $tokens;

    /** @return list<OAuthGrant> those that still work, the newest first */
    public function of(PlatformUser $user): array
    {
        return array_values(array_filter($this->grants->findStandingOf($user->getId()), static fn (OAuthGrant $g): bool => OsAccountAccess::counts($user, $g->getCreatedAt())));
    }

    /** Whether it is over now; false for an id that is no standing connection of this account. */
    public function end(PlatformUser $user, string $id, \DateTimeImmutable $now): bool
    {
        foreach ($this->of($user) as $grant) {
            if ($grant->getId() === $id) {
                $this->tokens->revoke($grant, $now);

                return true;
            }
        }

        return false;
    }
}
