<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Payload\Request;

use Semitexa\Authorization\Attribute\AsProtectedPayload;
use Semitexa\Core\Contract\ValidatablePayloadInterface;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Core\Tool\PartOfApp;
use Semitexa\Os\Application\Service\SettingsSkill;
use Semitexa\Os\Domain\Contract\OsStaffSurfaceInterface;

/**
 * Open or close this site's registration (OsRegistration), from Settings.
 *
 * Staff only: who may make an account on the site is the site's decision, an
 * owner's or an admin's, never an editor's or a member's.
 */
#[PartOfApp(SettingsSkill::class)]
#[AsProtectedPayload(
    path: '/os/registration',
    methods: ['POST'],
    responseWith: ResourceResponse::class,
    consumes: ['application/json'],
    produces: ['application/json'],
)]
final class RegistrationUpdatePayload implements ValidatablePayloadInterface, OsStaffSurfaceInterface
{
    private bool $open = false;

    /** @return array<string, list<string>> */
    public function validate(): array
    {
        return [];
    }

    public function isOpen(): bool
    {
        return $this->open;
    }

    public function setOpen(bool $open): void
    {
        $this->open = $open;
    }
}
