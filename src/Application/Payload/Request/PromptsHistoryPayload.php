<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Payload\Request;

use Semitexa\Authorization\Attribute\AsProtectedPayload;
use Semitexa\Os\Domain\Contract\OsStaffSurfaceInterface;
use Semitexa\Core\Contract\ValidatablePayloadInterface;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Core\Tool\PartOfApp;
use Semitexa\Os\Application\Service\OsWords;
use Semitexa\Os\Application\Service\PromptsSkill;

/**
 * Fetch the override version history for one prompt (current tenant), for the
 * Prompts editor's history panel. `id` comes from the query string.
 */
#[PartOfApp(PromptsSkill::class)]
#[AsProtectedPayload(
    path: '/os/prompts/history',
    methods: ['GET'],
    responseWith: ResourceResponse::class,
    produces: ['application/json'],
)]
final class PromptsHistoryPayload implements ValidatablePayloadInterface, OsStaffSurfaceInterface
{
    private string $id = '';

    /**
     * @return array<string, list<string>>
     */
    public function validate(): array
    {
        return $this->id === '' ? ['id' => [OsWords::ofConsole()->say('os.prompts.refused.no-prompt')]] : [];
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function setId(string $id): void
    {
        $this->id = $id;
    }
}
