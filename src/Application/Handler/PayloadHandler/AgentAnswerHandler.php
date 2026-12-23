<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Handler\PayloadHandler;

use Semitexa\Api\Application\Service\OAuth\OAuthIssuer;
use Semitexa\Core\Attribute\AsPayloadHandler;
use Semitexa\Core\Attribute\InjectAsMutable;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Contract\TypedHandlerInterface;
use Semitexa\Core\Http\HttpStatus;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Core\Request;
use Semitexa\Core\Session\SessionInterface;
use Semitexa\Os\Application\Payload\Request\AgentAnswerPayload;
use Semitexa\Os\Application\Service\OsAdminSession;
use Semitexa\Os\Application\Service\OsAgentConnection;
use Semitexa\Os\Application\Service\OsAuthPolicy;

/** Sends the browser back to the application with the person's answer. */
#[AsPayloadHandler(payload: AgentAnswerPayload::class, resource: ResourceResponse::class)]
final class AgentAnswerHandler implements TypedHandlerInterface
{
    #[InjectAsMutable]
    protected SessionInterface $session;

    #[InjectAsMutable]
    protected Request $request;

    #[InjectAsReadonly]
    protected OsAdminSession $admins;

    #[InjectAsReadonly]
    protected OsAgentConnection $agents;

    #[InjectAsReadonly]
    protected OsAuthPolicy $policy;

    public function handle(AgentAnswerPayload $payload, ResourceResponse $resource): ResourceResponse
    {
        $back = $this->agents->answer(
            $this->session,
            OAuthIssuer::for($this->request),
            $this->admins->principalHere($this->session),
            $payload->getAsked(),
            $payload->isAllowed(),
            new \DateTimeImmutable(),
        );

        return $resource
            ->setHeader('Cache-Control', 'no-store')
            ->setHeader('Referrer-Policy', 'no-referrer')
            ->setRedirect($back ?? $this->policy->shellPath(), HttpStatus::SeeOther->value);
    }
}
