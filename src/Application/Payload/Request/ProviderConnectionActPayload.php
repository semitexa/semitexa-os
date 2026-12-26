<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Payload\Request;

use Semitexa\Authorization\Attribute\AsProtectedPayload;
use Semitexa\Core\Attribute\RateLimit;
use Semitexa\Core\Contract\ValidatablePayloadInterface;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Core\RateLimit\RateLimitKey;
use Semitexa\Core\Tool\PartOfApp;
use Semitexa\Os\Application\Service\OsWords;
use Semitexa\Os\Application\Service\ProvidersSkill;
use Semitexa\Os\Domain\Contract\OsOperatorSurfaceInterface;

/** Check a stored connection with its provider, put it to use, or remove it. */
#[RateLimit(60, 3600, by: RateLimitKey::User)]
#[PartOfApp(ProvidersSkill::class)]
#[AsProtectedPayload(
    path: '/os/app/providers/act',
    methods: ['POST'],
    responseWith: ResourceResponse::class,
    consumes: ['application/json'],
    produces: ['application/json'],
)]
final class ProviderConnectionActPayload implements ValidatablePayloadInterface, OsOperatorSurfaceInterface
{
    public const string CHECK = 'check';
    public const string USE = 'use';
    public const string REMOVE = 'remove';

    private string $id = '';

    private int $revision = 0;

    private string $act = '';

    /** @return array<string, list<string>> */
    public function validate(): array
    {
        return in_array($this->act, [self::CHECK, self::USE, self::REMOVE], true)
            ? []
            : ['act' => [OsWords::ofConsole()->say('os.providers.refused.no-such-act')]];
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function setId(string $id): void
    {
        $this->id = trim($id);
    }

    public function getRevision(): int
    {
        return $this->revision;
    }

    public function setRevision(int $revision): void
    {
        $this->revision = $revision;
    }

    public function getAct(): string
    {
        return $this->act;
    }

    public function setAct(string $act): void
    {
        $this->act = trim($act);
    }
}
