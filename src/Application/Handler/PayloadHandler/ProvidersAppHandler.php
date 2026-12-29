<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Handler\PayloadHandler;

use Semitexa\Core\Attribute\AsPayloadHandler;
use Semitexa\Core\Attribute\InjectAsMutable;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Contract\TypedHandlerInterface;
use Semitexa\Core\Session\SessionInterface;
use Semitexa\Os\Application\Payload\Request\ProvidersAppPayload;
use Semitexa\Os\Application\Resource\Response\ProvidersAppResource;
use Semitexa\Os\Application\Service\ModelConnectionRequests;
use Semitexa\Os\Application\Service\ModelConnectionsView;
use Semitexa\Os\Application\Service\OsWords;

/** The window of the platform's connections to model providers, for the server's owner alone. */
#[AsPayloadHandler(payload: ProvidersAppPayload::class, resource: ProvidersAppResource::class)]
final class ProvidersAppHandler implements TypedHandlerInterface
{
    #[InjectAsMutable]
    protected SessionInterface $session;

    #[InjectAsReadonly]
    protected ModelConnectionRequests $requests;

    #[InjectAsReadonly]
    protected ModelConnectionsView $view;

    public function handle(ProvidersAppPayload $payload, ProvidersAppResource $resource): ProvidersAppResource
    {
        $words = OsWords::ofConsole()->throughoutThePage();
        $resource->setHeader('Cache-Control', 'no-store');
        if (!$this->requests->mayBeMadeBy($this->session)) {
            $resource->setStatusCode(403);

            return $resource->asWindow($words, null, [], [], []);
        }

        return $resource->asWindow($words, $this->view->connections($words), $this->view->ofSettings($words), $this->view->types(), $this->view->tasks($words));
    }
}
