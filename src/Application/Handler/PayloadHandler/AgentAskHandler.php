<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Handler\PayloadHandler;

use Semitexa\Api\Application\Service\OAuth\OAuthIssuer;
use Semitexa\Api\Application\Service\OAuth\OAuthMetadataResponse;
use Semitexa\Core\Attribute\AsPayloadHandler;
use Semitexa\Core\Attribute\InjectAsMutable;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Contract\TypedHandlerInterface;
use Semitexa\Core\Http\HttpStatus;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Core\Request;
use Semitexa\Core\Session\SessionInterface;
use Semitexa\Os\Application\Payload\Request\AgentAskPayload;
use Semitexa\Os\Application\Service\OsAgentConnection;
use Semitexa\Os\Application\Service\OsAuthPolicy;

/** Keeps the application's request and opens the desktop, which asks the person about it. */
#[AsPayloadHandler(payload: AgentAskPayload::class, resource: ResourceResponse::class)]
final class AgentAskHandler implements TypedHandlerInterface
{
    #[InjectAsMutable]
    protected SessionInterface $session;

    #[InjectAsMutable]
    protected Request $request;

    #[InjectAsReadonly]
    protected OsAgentConnection $agents;

    #[InjectAsReadonly]
    protected OsAuthPolicy $policy;

    public function handle(AgentAskPayload $payload, ResourceResponse $resource): ResourceResponse
    {
        $issuer = OAuthIssuer::for($this->request);
        if ($issuer === null) {
            return OAuthMetadataResponse::notFound($resource);
        }
        // The server's own copy: getQueryString() is built from the parsed parameters there, in
        // which one sent twice is no longer seen.
        $sent = $this->request->server['query_string'] ?? null;
        $refusedAt = $this->agents->ask($this->session, $issuer, is_string($sent) ? $sent : $this->request->getQueryString(), new \DateTimeImmutable());

        return $resource
            ->setHeader('Cache-Control', 'no-store')
            ->setHeader('Referrer-Policy', 'no-referrer')
            ->setRedirect($refusedAt ?? $this->policy->shellPath(), HttpStatus::SeeOther->value);
    }
}
