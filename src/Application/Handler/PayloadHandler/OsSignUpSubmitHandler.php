<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Handler\PayloadHandler;

use Semitexa\Core\Attribute\AsPayloadHandler;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Contract\TypedHandlerInterface;
use Semitexa\Os\Application\Payload\Request\OsSignUpSubmitPayload;
use Semitexa\Os\Application\Resource\Response\OsSignUpResource;
use Semitexa\Os\Application\Service\OsPasswordRefusal;
use Semitexa\Os\Application\Service\OsSignUpBrowser;
use Semitexa\Os\Application\Service\OsWords;
use Semitexa\Platform\User\Application\Service\SignUpService;
use Semitexa\Platform\User\Domain\Enum\SignUpOutcome;
use Semitexa\Platform\User\Domain\Model\SignUpResult;

/**
 * A sign-up: a pending member of this site and a mailed link (SignUpService).
 *
 * The answer is the same for a new address, one already signed up and one
 * that has an account: "check your mail", and a new secret for this browser
 * ({@see OsSignUpBrowser}), which the link is bound to. Only what the visitor
 * can fix themselves is told: the two passwords differ, the password rule, an
 * address no mail can go to.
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
        $form = fn (?string $error, int $minutes = 0): OsSignUpResource => $this
            ->page($resource, OsSignUpResource::FORM, $this->registration->signUpPath(), $error, ['minutes' => $minutes])
            ->withTyped($name, $email);

        if (!$this->csrfHolds($payload->getCsrfToken())) {
            return $form('os.login.refused.expired');
        }
        // Counted after the CSRF check, so a page elsewhere cannot spend a network's budget.
        if (($minutes = $this->limit('os-signup', self::LIMITS)) !== null) {
            $refused = $form('os.login.signup.refused.network', $minutes);
            $refused->setStatusCode(429);

            return $refused;
        }
        if ($payload->getPassword() !== $payload->getPasswordConfirm()) {
            return $form('os.login.signup.refused.passwords-differ');
        }
        $site = $this->registration->site();
        if ($site === null) {
            return $this->closed($resource);
        }

        // The mail speaks the language of this page: the request's own may be the site's default one.
        $words = OsWords::ofVisitor();
        $secret = $this->saysItIsFromHere() ? OsSignUpBrowser::newSecret() : '';
        $result = $words->during(fn (): SignUpResult => $this->signUp->register($email, $payload->getPassword(), $site, $name, browser: $secret));
        if ($result->outcome === SignUpOutcome::Accepted && $secret !== '') {
            $this->browser()->remember($secret, $this->signUp->browserSecretSeconds());
        }

        return match ($result->outcome) {
            SignUpOutcome::InvalidEmail => $form('os.login.signup.refused.address'),
            SignUpOutcome::PasswordRejected => $form(null)->withError(OsPasswordRefusal::said($payload->getPassword(), $result->passwordProblem, $words)),
            default => $this->page($resource, OsSignUpResource::SENT, '')->withToken('', $secret === ''),
        };
    }
}
