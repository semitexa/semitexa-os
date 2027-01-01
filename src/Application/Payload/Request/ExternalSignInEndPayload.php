<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Payload\Request;

use Semitexa\Authorization\Attribute\AsProtectedPayload;
use Semitexa\Core\Attribute\RateLimit;
use Semitexa\Core\Contract\ValidatablePayloadInterface;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Core\RateLimit\RateLimitKey;
use Semitexa\Core\Tool\PartOfApp;
use Semitexa\Os\Application\Service\SettingsSkill;
use Semitexa\Os\Domain\Contract\OsContentSurfaceInterface;
use Semitexa\Os\Domain\Contract\OsMemberSurfaceInterface;

/** Take a provider's account away from the ways to sign in to your own, by the id Settings lists it under. */
#[RateLimit(30, 300, by: RateLimitKey::User)]
#[PartOfApp(SettingsSkill::class)]
#[AsProtectedPayload(
    path: '/os/sign-in/end',
    methods: ['POST'],
    responseWith: ResourceResponse::class,
    consumes: ['application/json'],
    produces: ['application/json'],
)]
final class ExternalSignInEndPayload implements ValidatablePayloadInterface, OsContentSurfaceInterface, OsMemberSurfaceInterface
{
    private string $id = '';

    /** @return array<string, list<string>> */
    public function validate(): array
    {
        return $this->id === '' ? ['id' => ['Name the way to sign in to take away.']] : [];
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function setId(string $id): void
    {
        $this->id = trim($id);
    }
}
