<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Handler\PayloadHandler;

use Semitexa\Core\Attribute\AsPayloadHandler;
use Semitexa\Core\Attribute\InjectAsMutable;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Contract\TypedHandlerInterface;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Core\Session\SessionInterface;
use Semitexa\Os\Application\Payload\Request\TokenRevokePayload;
use Semitexa\Os\Application\Service\OsAdminSession;
use Semitexa\Os\Application\Service\OsPersonalTokens;
use Semitexa\Os\Application\Service\OsWords;

/** Revokes one of the signed-in account's own tokens; another account's id revokes nothing (404). */
#[AsPayloadHandler(payload: TokenRevokePayload::class, resource: ResourceResponse::class)]
final class TokenRevokeHandler implements TypedHandlerInterface
{
    #[InjectAsMutable]
    protected SessionInterface $session;

    #[InjectAsReadonly]
    protected OsAdminSession $admins;

    #[InjectAsReadonly]
    protected OsPersonalTokens $tokens;

    public function handle(TokenRevokePayload $payload, ResourceResponse $resource): ResourceResponse
    {
        $principal = $this->admins->currentPrincipal(isset($this->session) ? $this->session : null);
        $user = $principal?->user;
        if ($user === null) {
            return OsJsonAnswer::of($resource, 401, ['error' => OsWords::ofConsole()->say('os.settings.refused.sign-in')]);
        }
        if (!$principal->isActedAs() && $user->isPasswordIssuedByOperator()) {
            return OsJsonAnswer::of($resource, 403, ['error' => OsWords::ofConsole()->say('os.settings.refused.own-password-first')]);
        }

        return $this->tokens->revoke($user, $payload->getId(), $principal->act)
            ? OsJsonAnswer::of($resource, 200, ['ok' => true])
            : OsJsonAnswer::of($resource, 404, ['error' => OsWords::ofConsole()->say('os.settings.refused.no-such-token')]);
    }
}
