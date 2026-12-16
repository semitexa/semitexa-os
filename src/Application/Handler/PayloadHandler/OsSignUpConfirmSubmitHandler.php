<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Handler\PayloadHandler;

use Semitexa\Core\Attribute\AsPayloadHandler;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Contract\TypedHandlerInterface;
use Semitexa\Os\Application\Payload\Request\OsSignUpConfirmSubmitPayload;
use Semitexa\Os\Application\Resource\Response\OsSignUpResource;
use Semitexa\Platform\User\Application\Service\SignUpService;
use Semitexa\Platform\User\Domain\Enum\SignUpOutcome;

/** The link and the password signed up with: the member account becomes active. */
#[AsPayloadHandler(payload: OsSignUpConfirmSubmitPayload::class, resource: OsSignUpResource::class)]
final class OsSignUpConfirmSubmitHandler extends OsSignUpPages implements TypedHandlerInterface
{
    /** Confirmations per client address: [count, seconds]. */
    private const LIMITS = [[10, 600], [50, 86400]];

    #[InjectAsReadonly]
    protected SignUpService $signUp;

    public function handle(OsSignUpConfirmSubmitPayload $payload, OsSignUpResource $resource): OsSignUpResource
    {
        if (!$this->registration->isOpen() || $payload->getToken() === '') {
            return $this->closed($resource);
        }
        $again = fn (string $error): OsSignUpResource => $this
            ->page($resource, OsSignUpResource::CONFIRM, $this->registration->confirmPath(), $error)
            ->withToken($payload->getToken());

        if (!$this->csrfHolds($payload->getCsrfToken())) {
            return $again('This form expired. Please try again.');
        }
        if (($tooMany = $this->limit('os-signup-confirm', self::LIMITS)) !== null) {
            $refused = $again($tooMany);
            $refused->setStatusCode(429);

            return $refused;
        }

        return match ($this->signUp->verify($payload->getToken(), $payload->getPassword(), null, $this->registration->site())->outcome) {
            SignUpOutcome::Verified => $this->page($resource, OsSignUpResource::DONE, ''),
            SignUpOutcome::PasswordMismatch => $again('That is not the password you signed up with.'),
            default => $this
                ->page($resource, OsSignUpResource::FORM, $this->registration->signUpPath(), 'This link no longer works. Sign up again for a new one.')
                ->withTyped('', ''),
        };
    }
}
