<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Handler\PayloadHandler;

use Semitexa\Core\Attribute\AsPayloadHandler;
use Semitexa\Core\Attribute\InjectAsMutable;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Contract\TypedHandlerInterface;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Core\Session\SessionInterface;
use Semitexa\Os\Application\Payload\Request\ExternalSignInEndPayload;
use Semitexa\Os\Application\Service\OsAdminSession;
use Semitexa\Os\Application\Service\OsWords;
use Semitexa\Platform\User\Application\Service\ExternalAccounts;

/** Takes a way to sign in away from the signed-in account; the only one it has stays. */
#[AsPayloadHandler(payload: ExternalSignInEndPayload::class, resource: ResourceResponse::class)]
final class ExternalSignInEndHandler implements TypedHandlerInterface
{
    #[InjectAsMutable]
    protected SessionInterface $session;

    #[InjectAsReadonly]
    protected OsAdminSession $admins;

    #[InjectAsReadonly]
    protected ExternalAccounts $accounts;

    public function handle(ExternalSignInEndPayload $payload, ResourceResponse $resource): ResourceResponse
    {
        $words = OsWords::ofConsole();
        $principal = $this->admins->currentPrincipal($this->session);
        $refused = match (true) {
            $principal === null => [401, 'os.refused.sign-in'],
            $principal->isActedAs() => [403, 'os.settings.refused.ways-are-theirs'],
            $principal->user->isPasswordIssuedByOperator() => [403, 'os.refused.own-password-first'],
            !$this->accounts->mayDisconnect($principal->user) => [409, 'os.settings.refused.only-way-in'],
            !$this->accounts->disconnect($principal->user, $payload->getId()) => [404, 'os.settings.refused.no-such-way'],
            default => null,
        };

        return $refused === null
            ? OsJsonAnswer::of($resource, 200, ['ok' => true])
            : OsJsonAnswer::of($resource, $refused[0], ['error' => $words->say($refused[1])]);
    }
}
