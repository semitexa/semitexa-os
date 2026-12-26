<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Handler\PayloadHandler;

use Semitexa\Core\Attribute\AsPayloadHandler;
use Semitexa\Core\Attribute\InjectAsMutable;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Contract\TypedHandlerInterface;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Core\Request;
use Semitexa\Core\Session\SessionInterface;
use Semitexa\Os\Application\Payload\Request\ProviderConnectionSavePayload;
use Semitexa\Os\Application\Service\ModelConnectionDesk;
use Semitexa\Os\Application\Service\ModelConnectionRequests;

/** Stores a connection to a model provider, once its provider took it. */
#[AsPayloadHandler(payload: ProviderConnectionSavePayload::class, resource: ResourceResponse::class)]
final class ProviderConnectionSaveHandler implements TypedHandlerInterface
{
    #[InjectAsMutable]
    protected SessionInterface $session;

    #[InjectAsMutable]
    protected Request $request;

    #[InjectAsReadonly]
    protected ModelConnectionRequests $requests;

    #[InjectAsReadonly]
    protected ModelConnectionDesk $desk;

    public function handle(ProviderConnectionSavePayload $payload, ResourceResponse $resource): ResourceResponse
    {
        return $this->requests->answer(
            $resource,
            $this->session,
            $this->request->getHeader('User-Agent'),
            fn (string $by, \DateTimeImmutable $now): array => $this->desk->save($payload->wanted(), $payload->getApiKey(), $by, $now, $payload->getRoutes()),
        );
    }
}
