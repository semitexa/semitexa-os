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
 * Save or reset one tenant prompt override from the Prompts editor.
 * `action` is "save" (persist {@see $system} as the override) or "reset"
 * (remove the override, falling back to the catalog).
 */
#[PartOfApp(PromptsSkill::class)]
#[AsProtectedPayload(
    path: '/os/prompts/save',
    methods: ['POST'],
    responseWith: ResourceResponse::class,
    consumes: ['application/json'],
    produces: ['application/json'],
)]
final class PromptsSavePayload implements ValidatablePayloadInterface, OsStaffSurfaceInterface
{
    public const array ACTIONS = ['save', 'reset', 'restore'];

    private string $id = '';

    private string $action = 'save';

    private string $system = '';

    private string $version = '';

    /**
     * @return array<string, list<string>>
     */
    public function validate(): array
    {
        $errors = [];
        $words = OsWords::ofConsole();
        if ($this->id === '') {
            $errors['id'] = [$words->say('os.prompts.refused.no-prompt')];
        }
        if (!in_array($this->action, self::ACTIONS, true)) {
            $errors['action'] = [$words->say('os.prompts.refused.action', ['actions' => implode(', ', self::ACTIONS)])];
        }
        if ($this->action === 'save' && trim($this->system) === '') {
            $errors['system'] = [$words->say('os.prompts.refused.empty')];
        }
        if ($this->action === 'restore' && !ctype_digit($this->version)) {
            $errors['version'] = [$words->say('os.prompts.refused.no-version')];
        }

        return $errors;
    }

    public function getVersion(): string
    {
        return $this->version;
    }

    public function setVersion(string $version): void
    {
        $this->version = $version;
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function setId(string $id): void
    {
        $this->id = $id;
    }

    public function getAction(): string
    {
        return $this->action;
    }

    public function setAction(string $action): void
    {
        $this->action = $action;
    }

    public function getSystem(): string
    {
        return $this->system;
    }

    public function setSystem(string $system): void
    {
        $this->system = $system;
    }
}
