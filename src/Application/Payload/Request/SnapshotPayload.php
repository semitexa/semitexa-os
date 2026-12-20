<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Payload\Request;

use Semitexa\Authorization\Attribute\AsProtectedPayload;
use Semitexa\Os\Domain\Contract\OsContentSurfaceInterface;
use Semitexa\Os\Domain\Contract\OsMemberSurfaceInterface;
use Semitexa\Core\Contract\ValidatablePayloadInterface;
use Semitexa\Core\Http\Response\ResourceResponse;

/**
 * Read the OS State Snapshot — the recent-session summary the Awakening screen
 * restores ("continue where you were", concept §2).
 *
 * A member's shell reads it on boot, and it holds only their own log: a member never falls back
 * to the site's (idea-os-member-shell-403-preferences-snapshot).
 */
#[AsProtectedPayload(
    path: '/os/snapshot',
    methods: ['GET'],
    responseWith: ResourceResponse::class,
    produces: ['application/json'],
)]
final class SnapshotPayload implements ValidatablePayloadInterface, OsContentSurfaceInterface, OsMemberSurfaceInterface
{
    /**
     * @return array<string, list<string>>
     */
    public function validate(): array
    {
        return [];
    }
}
