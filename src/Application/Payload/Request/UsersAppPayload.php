<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Payload\Request;

use Semitexa\Authorization\Attribute\AsProtectedPayload;
use Semitexa\Os\Application\Resource\Response\UsersAppResource;
use Semitexa\Os\Domain\Contract\OsStaffSurfaceInterface;

/**
 * The Users window: the list, or with `ref` one user's card. For an owner or
 * an admin; an editor and a member are refused at the gate.
 */
#[AsProtectedPayload(
    path: '/os/app/users',
    methods: ['GET'],
    responseWith: UsersAppResource::class,
)]
final class UsersAppPayload implements OsStaffSurfaceInterface
{
    private string $ref = '';

    /** The id of the user whose card to show; empty for the list. */
    public function getRef(): string
    {
        return $this->ref;
    }

    public function setRef(string $ref): void
    {
        $this->ref = trim($ref);
    }
}
