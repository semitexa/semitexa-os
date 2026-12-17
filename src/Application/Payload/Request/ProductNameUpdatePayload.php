<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Payload\Request;

use Semitexa\Authorization\Attribute\AsProtectedPayload;
use Semitexa\Core\Contract\ValidatablePayloadInterface;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Os\Domain\Contract\OsStaffSurfaceInterface;
use Semitexa\Platform\User\Application\Service\ProductName;

/** The site's product name, set by its owner or admin; blank takes it away. */
#[AsProtectedPayload(
    path: '/os/product-name',
    methods: ['POST'],
    responseWith: ResourceResponse::class,
    consumes: ['application/json'],
    produces: ['application/json'],
)]
final class ProductNameUpdatePayload implements ValidatablePayloadInterface, OsStaffSurfaceInterface
{
    private string $name = '';

    public function validate(): array
    {
        // Folded to one line first (a name of spaces and line breaks is a blank, not too long),
        // and measured before clean() would cut it.
        return mb_strlen(trim((string) preg_replace('/\s+/u', ' ', $this->name))) > ProductName::MAX
            ? ['name' => [sprintf('A product name is at most %d characters.', ProductName::MAX)]]
            : [];
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): void
    {
        // Folded to one line before any bound: cut first, leading spaces could eat the budget and an
        // over-long name would pass as blank. Held whole until validate() so it is refused, not shortened.
        $this->name = mb_substr(trim((string) preg_replace('/\s+/u', ' ', $name)), 0, 4 * ProductName::MAX);
    }
}
