<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Payload\Request;

use Semitexa\Authorization\Attribute\AsProtectedPayload;
use Semitexa\Core\Contract\ValidatablePayloadInterface;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Core\Tool\PartOfApp;
use Semitexa\Os\Application\Service\SettingsSkill;
use Semitexa\Os\Domain\Contract\OsStaffSurfaceInterface;

/** The app the site opens on arrival, set by its owner or admin; blank takes it away. */
#[PartOfApp(SettingsSkill::class)]
#[AsProtectedPayload(
    path: '/os/home-app',
    methods: ['POST'],
    responseWith: ResourceResponse::class,
    consumes: ['application/json'],
    produces: ['application/json'],
)]
final class HomeAppUpdatePayload implements ValidatablePayloadInterface, OsStaffSurfaceInterface
{
    private string $app = '';

    public function validate(): array
    {
        return strlen($this->app) > 100 ? ['app' => ['That is not the name of an app.']] : [];
    }

    public function getApp(): string
    {
        return $this->app;
    }

    public function setApp(string $app): void
    {
        $this->app = trim(substr($app, 0, 200));
    }
}
