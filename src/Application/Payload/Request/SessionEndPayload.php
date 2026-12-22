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

/**
 * End one of your own sessions, by the id the Settings list shows, or every one but this
 * (tk-osbase-account-security). Only the signed-in account's own sessions can be named: the
 * registry ends a row by account and id together.
 */
#[RateLimit(20, 300, by: RateLimitKey::User)]
#[PartOfApp(SettingsSkill::class)]
#[AsProtectedPayload(
    path: '/os/sessions/end',
    methods: ['POST'],
    responseWith: ResourceResponse::class,
    consumes: ['application/json'],
    produces: ['application/json'],
)]
final class SessionEndPayload implements ValidatablePayloadInterface, OsContentSurfaceInterface, OsMemberSurfaceInterface
{
    private string $id = '';
    private bool $others = false;

    /** @return array<string, list<string>> */
    public function validate(): array
    {
        if (($this->id === '') === !$this->others) {
            return ['id' => ['Name one session, or ask to end the others.']];
        }

        return [];
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function setId(string $id): void
    {
        $this->id = trim($id);
    }

    public function isOthers(): bool
    {
        return $this->others;
    }

    public function setOthers(bool $others): void
    {
        $this->others = $others;
    }
}
