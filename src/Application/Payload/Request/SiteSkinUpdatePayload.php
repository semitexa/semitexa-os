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
 * The site's look, set by its owner or admin: 'share' makes their own skin the site's, 'clear'
 * takes it away. The action is named, never implied: a body without one changes nothing.
 */
#[PartOfApp(SettingsSkill::class)]
#[AsProtectedPayload(
    path: '/os/site-skin',
    methods: ['POST'],
    responseWith: ResourceResponse::class,
    consumes: ['application/json'],
    produces: ['application/json'],
)]
final class SiteSkinUpdatePayload implements ValidatablePayloadInterface, OsStaffSurfaceInterface
{
    public const SHARE = 'share';
    public const CLEAR = 'clear';

    private ?string $action = null;

    public function validate(): array
    {
        return in_array($this->action, [self::SHARE, self::CLEAR], true)
            ? []
            : ['action' => ['Say share or clear.']];
    }

    public function getAction(): string
    {
        return (string) $this->action;
    }

    public function setAction(string $action): void
    {
        $this->action = $action;
    }
}
