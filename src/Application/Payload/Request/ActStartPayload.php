<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Payload\Request;

use Semitexa\Authorization\Attribute\AsProtectedPayload;
use Semitexa\Core\Attribute\RateLimit;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Core\RateLimit\RateLimitKey;
use Semitexa\Os\Domain\Contract\OsOperatorSurfaceInterface;
use Semitexa\Platform\User\Application\Service\ActingAsUser;

/**
 * "Sign in as this user" on a user card, posted by users-app.js. A refusal is read in the card's own
 * window; otherwise the whole desktop goes on as the user, on their site. Only an owner.
 */
#[RateLimit(30, 3600, by: RateLimitKey::User)]
#[AsProtectedPayload(
    path: '/os/app/users/act',
    methods: ['POST'],
    responseWith: ResourceResponse::class,
    consumes: ['application/json'],
    produces: ['application/json'],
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
