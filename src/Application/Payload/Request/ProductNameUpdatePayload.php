<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Payload\Request;

use Semitexa\Authorization\Attribute\AsProtectedPayload;
use Semitexa\Core\Contract\ValidatablePayloadInterface;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Core\Tool\PartOfApp;
use Semitexa\Os\Application\Service\OsWords;
use Semitexa\Os\Application\Service\SettingsSkill;
use Semitexa\Os\Domain\Contract\OsStaffSurfaceInterface;
use Semitexa\Platform\User\Application\Service\ProductName;

/** The site's product name, set by its owner or admin; an explicit blank takes it away. */
#[PartOfApp(SettingsSkill::class)]
#[AsProtectedPayload(
    path: '/os/product-name',
    methods: ['POST'],
    responseWith: ResourceResponse::class,
    consumes: ['application/json'],
    produces: ['application/json'],
)]
final class ProductNameUpdatePayload implements ValidatablePayloadInterface, OsStaffSurfaceInterface
{
    /** Null when the request named no name: '' clears the site's name, a missing field must not. */
    private ?string $name = null;

    /**
     * @return array<string, list<string>>
     */
    public function validate(): array
    {
        if ($this->name === null) {
            return ['name' => ['A product name is required; send "" to clear it.']];
        }

        // Folded to one line first (a name of spaces and line breaks is a blank, not too long),
        // and measured before clean() would cut it.
        return mb_strlen(trim((string) preg_replace('/\s+/u', ' ', $this->name))) > ProductName::MAX
            ? ['name' => [OsWords::ofConsole()->say('os.settings.refused.long-product-name', ['max' => ProductName::MAX])]]
            : [];
    }

    public function getName(): string
    {
        return $this->name ?? '';
    }

    public function setName(string $name): void
    {
        // Folded to one line before any bound: cut first, leading spaces could eat the budget and an
        // over-long name would pass as blank. Held whole until validate() so it is refused, not shortened.
        $this->name = mb_substr(trim((string) preg_replace('/\s+/u', ' ', $name)), 0, 4 * ProductName::MAX);
    }
}
