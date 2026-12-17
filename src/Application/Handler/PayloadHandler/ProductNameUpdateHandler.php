<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Handler\PayloadHandler;

use Semitexa\Core\Attribute\AsPayloadHandler;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Contract\TypedHandlerInterface;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Os\Application\Payload\Request\ProductNameUpdatePayload;
use Semitexa\Os\Application\Service\OsProductName;

/**
 * Sets the current site's product name (tk-osbase-product-branding). Answers what is kept and
 * what the site now shows: its own name, or the install's default when it set none.
 */
#[AsPayloadHandler(payload: ProductNameUpdatePayload::class, resource: ResourceResponse::class)]
final class ProductNameUpdateHandler implements TypedHandlerInterface
{
    #[InjectAsReadonly]
    protected OsProductName $names;

    public function handle(ProductNameUpdatePayload $payload, ResourceResponse $resource): ResourceResponse
    {
        $kept = $this->names->setSiteName($payload->getName());
        $body = ['ok' => true, 'name' => $kept, 'shown' => $this->names->here()];

        return $resource
            ->setStatusCode(200)
            ->setContent((string) json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))
            ->setHeader('Content-Type', 'application/json')
            ->setHeader('Cache-Control', 'no-store');
    }
}
