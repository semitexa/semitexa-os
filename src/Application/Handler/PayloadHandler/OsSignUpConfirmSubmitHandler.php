<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Handler\PayloadHandler;

use Semitexa\Core\Attribute\AsPayloadHandler;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Contract\TypedHandlerInterface;
use Semitexa\Core\Log\FallbackErrorLogger;
use Semitexa\Os\Application\Payload\Request\OsSignUpConfirmSubmitPayload;
use Semitexa\Os\Application\Resource\Response\OsSignUpResource;
use Semitexa\Os\Application\Service\OsAdminSession;
use Semitexa\Os\Application\Service\OsClientLabel;
use Semitexa\Os\Application\Service\OsLanguages;
use Semitexa\Platform\User\Application\Service\SignUpService;
use Semitexa\Platform\User\Domain\Contract\PlatformUserRepositoryInterface;
use Semitexa\Platform\User\Domain\Enum\SignUpOutcome;
use Semitexa\Platform\User\Domain\Model\PlatformUser;

/**
 * The link, from the browser that signed up or with the password signed up
 * with: the member account becomes active, and whoever confirmed it is signed
 * in, since either shows that the account is theirs.
 */
#[AsPayloadHandler(payload: OsSignUpConfirmSubmitPayload::class, resource: OsSignUpResource::class)]
final class OsSignUpConfirmSubmitHandler extends OsSignUpPages implements TypedHandlerInterface
{
    /** Confirmations per client address: [count, seconds]. */
    private const LIMITS = [[10, 600], [50, 86400]];

    #[InjectAsReadonly]
    protected SignUpService $signUp;

    #[InjectAsReadonly]
    protected OsAdminSession $admins;

    #[InjectAsReadonly]
    protected PlatformUserRepositoryInterface $users;

    public function handle(OsSignUpConfirmSubmitPayload $payload, OsSignUpResource $resource): OsSignUpResource
    {
        if (!$this->registration->isOpen() || $payload->getToken() === '') {
            return $this->closed($resource);
        }
        $secret = $this->browser()->secret();
        $again = fn (?string $error, int $minutes = 0): OsSignUpResource => $this
            ->page($resource, OsSignUpResource::CONFIRM, $this->registration->confirmPath(), $error, ['minutes' => $minutes])
            ->withToken($payload->getToken(), !SignUpService::isOfBrowser($payload->getToken(), $secret))
            ->withSignUp($this->registration->signUpPath());

        if (!$this->csrfHolds($payload->getCsrfToken())) {
            return $again('os.login.refused.expired');
        }
        if (($minutes = $this->limit('os-signup-confirm', self::LIMITS)) !== null) {
            $refused = $again('os.login.signup.refused.network', $minutes);
            $refused->setStatusCode(429);

            return $refused;
        }
        // Before the link is spent: the sign-in below replaces an act under way here.
        $this->admins->assertActReadable($this->session);

        $result = $this->signUp->verify($payload->getToken(), $payload->getPassword(), null, $this->registration->site(), $secret);

        return match ($result->outcome) {
            SignUpOutcome::Verified => $this->confirmed($resource, $result->user),
            // No password, and the browser is not the one: the page asks for it, nobody did wrong.
            SignUpOutcome::PasswordMismatch => $again($payload->getPassword() === '' ? null : 'os.login.signup.refused.other-password'),
            default => $this->deadLink($resource),
        };
    }

    private function confirmed(OsSignUpResource $resource, ?PlatformUser $user): OsSignUpResource
    {
        $this->browser()->forget();
        $ready = fn (): OsSignUpResource => $this->page($resource, OsSignUpResource::DONE, '');
        // A listener of the confirmation may have kept the account out, and an install may ask nobody to sign in.
        if ($user === null || !$this->policy->isRequired() || !$user->canAuthenticate() || !$this->admins->isLetInHere($user)) {
            return $ready();
        }
        try {
            $this->admins->signIn($this->session, $user, OsClientLabel::of($this->request->getHeader('User-Agent')), language: OsLanguages::ofVisitor($this->request));
        } catch (\Throwable $e) {
            // The account is confirmed and the link spent: the page that says so has the way to sign in.
            FallbackErrorLogger::log('A person who confirmed their account could not be signed in', ['user' => $user->getId(), 'error' => $e->getMessage()]);

            return $ready();
        }
        try {
            $this->users->update($user->withSuccessfulLogin());
        } catch (\Throwable $e) {
            FallbackErrorLogger::log('The first sign-in of an account was not noted', ['user' => $user->getId(), 'error' => $e->getMessage()]);
        }

        return $resource->setRedirect($this->policy->shellPath());
    }
}
