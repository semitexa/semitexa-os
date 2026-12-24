<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Handler\PayloadHandler;

use Semitexa\Core\Attribute\AsPayloadHandler;
use Semitexa\Core\Attribute\InjectAsMutable;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Contract\TypedHandlerInterface;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Core\Session\SessionInterface;
use Semitexa\Os\Application\Payload\Request\AgentEndPayload;
use Semitexa\Os\Application\Service\OsAdminSession;
use Semitexa\Os\Application\Service\OsConnectedApps;
use Semitexa\Os\Application\Service\OsWords;

/** Ends one of the signed-in account's connected applications; what it holds stops working at once. */
#[AsPayloadHandler(payload: AgentEndPayload::class, resource: ResourceResponse::class)]
final class AgentEndHandler implements TypedHandlerInterface
{
    #[InjectAsMutable]
    protected SessionInterface $session;

    #[InjectAsReadonly]
    protected OsAdminSession $admins;

    #[InjectAsReadonly]
    protected OsConnectedApps $apps;

    public function handle(AgentEndPayload $payload, ResourceResponse $resource): ResourceResponse
    {
        $principal = $this->admins->currentPrincipal(isset($this->session) ? $this->session : null);
        if ($principal === null) {
            return OsJsonAnswer::of($resource, 401, ['error' => OsWords::ofConsole()->say('os.settings.refused.sign-in')]);
        }
        if ($principal->isActedAs()) {
            return OsJsonAnswer::of($resource, 403, ['error' => OsWords::ofConsole()->say('os.settings.refused.connections-are-theirs')]);
        }
        if ($principal->user->isPasswordIssuedByOperator()) {
            return OsJsonAnswer::of($resource, 403, ['error' => OsWords::ofConsole()->say('os.settings.refused.own-password-first')]);
        }

        return $this->apps->end($principal->user, $payload->getId(), new \DateTimeImmutable())
            ? OsJsonAnswer::of($resource, 200, ['ok' => true])
            : OsJsonAnswer::of($resource, 404, ['error' => OsWords::ofConsole()->say('os.settings.refused.no-such-connection')]);
    }
}
