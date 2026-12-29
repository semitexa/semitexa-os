<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Handler\PayloadHandler;

use Semitexa\Core\Attribute\AsPayloadHandler;
use Semitexa\Core\Attribute\InjectAsMutable;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Contract\TypedHandlerInterface;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Core\Session\SessionInterface;
use Semitexa\Os\Application\Payload\Request\TokenIssuePayload;
use Semitexa\Os\Application\Service\OsAdminSession;
use Semitexa\Os\Application\Service\OsPersonalTokens;
use Semitexa\Os\Application\Service\OsWords;
use Semitexa\Os\Domain\Exception\TokenRefusedException;

/**
 * Creates a personal access token for the signed-in account and answers it once: only its hash
 * is kept. Refused to a session signed in with an operator-issued password, as Settings shows it
 * nothing but the password form.
 */
#[AsPayloadHandler(payload: TokenIssuePayload::class, resource: ResourceResponse::class)]
final class TokenIssueHandler implements TypedHandlerInterface
{
    #[InjectAsMutable]
    protected SessionInterface $session;

    #[InjectAsReadonly]
    protected OsAdminSession $admins;

    #[InjectAsReadonly]
    protected OsPersonalTokens $tokens;

    public function handle(TokenIssuePayload $payload, ResourceResponse $resource): ResourceResponse
    {
        $principal = $this->admins->currentPrincipal(isset($this->session) ? $this->session : null);
        $user = $principal?->user;
        if ($user === null) {
            return OsJsonAnswer::of($resource, 401, ['error' => OsWords::ofConsole()->say('os.refused.sign-in')]);
        }
        if (!OsPersonalTokens::areMadeInSettings()) {
            return OsJsonAnswer::of($resource, 403, ['error' => OsWords::ofConsole()->say('os.settings.refused.no-tokens-here')]);
        }
        if (!$principal->isActedAs() && $user->isPasswordIssuedByOperator()) {
            return OsJsonAnswer::of($resource, 403, ['error' => OsWords::ofConsole()->say('os.refused.own-password-first')]);
        }

        try {
            $issued = $this->tokens->issue($user, $payload->getName(), $principal->act, $payload->getDays());
        } catch (TokenRefusedException $e) {
            return OsJsonAnswer::of($resource, 422, ['errors' => ['name' => [$e->getMessage()]]]);
        }

        return OsJsonAnswer::of($resource, 201, [
            'ok' => true,
            'id' => $issued->credential->getId(),
            'name' => $issued->credential->getClientName(),
            'token' => $issued->token,
        ]);
    }
}
