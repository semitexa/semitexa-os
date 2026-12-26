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
use Semitexa\Os\Application\Payload\Request\ProviderConnectionActPayload;
use Semitexa\Os\Application\Service\ModelConnectionDesk;
use Semitexa\Os\Application\Service\ModelConnectionRequests;

/** Checks a stored connection with its provider, puts it to use, or removes it. */
#[AsPayloadHandler(payload: ProviderConnectionActPayload::class, resource: ResourceResponse::class)]
final class ProviderConnectionActHandler implements TypedHandlerInterface
{
    #[InjectAsMutable]
    protected SessionInterface $session;

    #[InjectAsMutable]
    protected Request $request;

    #[InjectAsReadonly]
    protected ModelConnectionRequests $requests;

    #[InjectAsReadonly]
    protected ModelConnectionDesk $desk;

    public function handle(ProviderConnectionActPayload $payload, ResourceResponse $resource): ResourceResponse
    {
        return $this->requests->answer(
            $resource,
            $this->session,
            $this->request->getHeader('User-Agent'),
            fn (): array => match ($payload->getAct()) {
                ProviderConnectionActPayload::USE => [$this->desk->choose($payload->getId(), $payload->getRevision()), 'used'],
                ProviderConnectionActPayload::REMOVE => [$this->desk->remove($payload->getId(), $payload->getRevision()), 'removed'],
                default => [$this->desk->check($payload->getId()), ModelConnectionRequests::CHECKED],
            },
        );
    }
}
