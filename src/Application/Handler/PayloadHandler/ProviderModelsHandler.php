<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Handler\PayloadHandler;

use Semitexa\Core\Attribute\AsPayloadHandler;
use Semitexa\Core\Attribute\InjectAsMutable;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Contract\TypedHandlerInterface;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Core\Session\SessionInterface;
use Semitexa\Os\Application\Payload\Request\ProviderModelsPayload;
use Semitexa\Os\Application\Service\ModelConnectionDesk;
use Semitexa\Os\Application\Service\ModelConnectionRequests;

/** Asks a provider for its models, so that a person need not know their names. */
#[AsPayloadHandler(payload: ProviderModelsPayload::class, resource: ResourceResponse::class)]
final class ProviderModelsHandler implements TypedHandlerInterface
{
    #[InjectAsMutable]
    protected SessionInterface $session;

    #[InjectAsReadonly]
    protected ModelConnectionRequests $requests;

    #[InjectAsReadonly]
    protected ModelConnectionDesk $desk;

    public function handle(ProviderModelsPayload $payload, ResourceResponse $resource): ResourceResponse
    {
        return $this->requests->models($resource, $this->session, fn (): ?array => $this->desk->models($payload->wanted(), $payload->getApiKey()));
    }
}
