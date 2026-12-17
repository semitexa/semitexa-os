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
        $user = $this->admins->current(isset($this->session) ? $this->session : null);
        if ($user === null) {
            return OsJsonAnswer::of($resource, 401, ['error' => 'Sign in to the console first.']);
        }
        if ($user->isPasswordIssuedByOperator()) {
            return OsJsonAnswer::of($resource, 403, ['error' => 'Choose your own password first.']);
        }

        return $this->tokens->revoke($user, $payload->getId())
            ? OsJsonAnswer::of($resource, 200, ['ok' => true])
            : OsJsonAnswer::of($resource, 404, ['error' => 'No such token of yours.']);
    }
}
