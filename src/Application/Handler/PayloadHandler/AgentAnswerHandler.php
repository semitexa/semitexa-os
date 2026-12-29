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
use Semitexa\Os\Application\Payload\Request\AgentAnswerPayload;
use Semitexa\Os\Application\Payload\Session\OsAgentRequestSegment;
use Semitexa\Os\Application\Service\OsAdminSession;
use Semitexa\Os\Application\Service\OsAgentConnection;
use Semitexa\Os\Application\Service\OsAgentRedirect;
use Semitexa\Os\Application\Service\OsAuthPolicy;

/** Sends the browser back to the application with the person's answer, or to the sign-in page with the request kept for another account. */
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
        [$issuer, $principal, $now] = [$this->agents->issuer($this->request), $this->admins->principalHere($this->session), new \DateTimeImmutable()];
        if ($payload->isSwitch()) {
            $carried = $this->agents->forAnotherAccount($this->session, $issuer, $principal, $payload->getAsked(), $now);

            return OsAgentRedirect::send($resource, null, $carried === null ? $this->policy->shellPath() : $this->signedOutWith($carried));
        }
        if ($payload->isClosed()) {
            $this->agents->close($this->session, $payload->getAsked());

            return OsAgentRedirect::send($resource, null, $this->policy->shellPath());
        }
        $back = $this->agents->answer($this->session, $issuer, $principal, $payload->getAsked(), $payload->isAllowed(), $now);

        return OsAgentRedirect::send($resource, $back, $this->policy->shellPath());
    }

    /** Signing out drops the request, asked of this person: it is put back for the one who signs in, who is asked anew. */
    private function signedOutWith(OsAgentRequestSegment $carried): string
    {
        // First what the owner does as a user of another site: with an act under way a sign-out ends only that.
        $this->admins->stopActing($this->session);
        $this->admins->signOut($this->session);
        $this->session->setPayload($carried);
        $this->admins->rememberIntendedPath($this->session, $this->policy->shellPath());

        return $this->policy->loginPath();
    }
}
