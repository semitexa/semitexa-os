<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Payload\Request;

use Semitexa\Authorization\Attribute\AsProtectedPayload;
use Semitexa\Os\Domain\Contract\OsContentSurfaceInterface;
use Semitexa\Os\Domain\Contract\OsMemberSurfaceInterface;
use Semitexa\Core\Contract\ValidatablePayloadInterface;
use Semitexa\Core\Http\Response\ResourceResponse;

/**
 * Read the OS preferences (v0: the assistant's name) — used by the shell to
 * refresh the name after a rename, and by the Settings dialog to prefill.
 *
 * A member's shell reads it on boot: their own name, theme, language and layouts, and the
 * site's assistant name (idea-os-member-shell-403-preferences-snapshot).
 */
#[AsProtectedPayload(
    path: '/os/preferences',
    methods: ['GET'],
    responseWith: ResourceResponse::class,
    produces: ['application/json'],
)]
final class PreferencesPayload implements ValidatablePayloadInterface, OsContentSurfaceInterface, OsMemberSurfaceInterface
{
    /**
     * @return array<string, list<string>>
     */
    public function validate(): array
    {
        return [];
    }
}
