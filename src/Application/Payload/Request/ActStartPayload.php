<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Payload\Request;

use Semitexa\Authorization\Attribute\AsProtectedPayload;
use Semitexa\Core\Attribute\RateLimit;
use Semitexa\Core\RateLimit\RateLimitKey;
use Semitexa\Os\Application\Resource\Response\OsActResource;
use Semitexa\Os\Domain\Contract\OsOperatorSurfaceInterface;
use Semitexa\Platform\User\Application\Service\ActingAsUser;

/**
 * "Sign in as this user" on a user card, posted into a new tab: the answer sends that tab to the
 * user's own site. A plain form, since the site may be another host. Only an owner.
 */
#[RateLimit(30, 3600, by: RateLimitKey::User)]
#[AsProtectedPayload(
    path: '/os/app/users/act',
    methods: ['POST'],
    responseWith: OsActResource::class,
    consumes: ['application/x-www-form-urlencoded'],
)]
final class ActStartPayload implements OsOperatorSurfaceInterface
{
    private string $userId = '';
    private string $reason = '';
    private int $minutes = ActingAsUser::DEFAULT_MINUTES;

    public function getUserId(): string
    {
        return $this->userId;
    }

    public function setUserId(string $userId): void
    {
        $this->userId = trim($userId);
    }

    public function getReason(): string
    {
        return $this->reason;
    }

    public function setReason(string $reason): void
    {
        $this->reason = trim($reason);
    }

    public function getMinutes(): int
    {
        return $this->minutes;
    }

    public function setMinutes(int $minutes): void
    {
        $this->minutes = $minutes;
    }
}
