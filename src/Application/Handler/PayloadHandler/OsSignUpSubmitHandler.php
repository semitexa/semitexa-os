<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Handler\PayloadHandler;

use Semitexa\Core\Attribute\AsPayloadHandler;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Contract\TypedHandlerInterface;
use Semitexa\Os\Application\Payload\Request\OsSignUpSubmitPayload;
use Semitexa\Os\Application\Resource\Response\OsSignUpResource;
use Semitexa\Platform\User\Application\Service\SignUpService;
use Semitexa\Platform\User\Domain\Enum\SignUpOutcome;

/**
 * A sign-up: a pending member of this site and a mailed link (SignUpService).
 *
 * The answer is the same for a new address, one already signed up and one
 * that has an account: "check your mail". Only what the visitor can fix
 * themselves is told: the two passwords differ, the password rule, an address
 * no mail can go to.
 */
#[AsPayloadHandler(payload: OsSignUpSubmitPayload::class, resource: OsSignUpResource::class)]
final class OsSignUpSubmitHandler extends OsSignUpPages implements TypedHandlerInterface
{
    /** Sign-ups per client address: [count, seconds]. Each address's mails are limited by SignUpService too. */
    private const LIMITS = [[5, 600], [20, 86400]];

    #[InjectAsReadonly]
    protected SignUpService $signUp;

    public function handle(OsSignUpSubmitPayload $payload, OsSignUpResource $resource): OsSignUpResource
    {
        if (!$this->registration->isOpen()) {
            return $this->closed($resource);
        }
        $name = mb_substr(trim($payload->getName()), 0, 120);
        $email = trim($payload->getEmail());
        $form = fn (string $error): OsSignUpResource => $this
            ->page($resource, OsSignUpResource::FORM, $this->registration->signUpPath(), $error)
            ->withTyped($name, $email);

        if (!$this->csrfHolds($payload->getCsrfToken())) {
            return $form('This form expired. Please try again.');
        }
        // Counted after the CSRF check, so a page elsewhere cannot spend a network's budget.
        if (($tooMany = $this->limit('os-signup', self::LIMITS)) !== null) {
            $refused = $form($tooMany);
            $refused->setStatusCode(429);

            return $refused;
        }
        if ($payload->getPassword() !== $payload->getPasswordConfirm()) {
            return $form('The two passwords differ.');
        }
        $site = $this->registration->site();
        if ($site === null) {
            return $this->closed($resource);
        }

        $result = $this->signUp->register($email, $payload->getPassword(), $site, $name);

        return match ($result->outcome) {
            SignUpOutcome::InvalidEmail => $form('That is not an address a mail can go to.'),
            SignUpOutcome::PasswordRejected => $form($result->passwordProblem ?? 'Choose a longer password.'),
            default => $this->page($resource, OsSignUpResource::SENT, ''),
        };
    }
}
