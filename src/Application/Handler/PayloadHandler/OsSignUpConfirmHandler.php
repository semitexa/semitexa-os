<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Handler\PayloadHandler;

use Semitexa\Core\Attribute\AsPayloadHandler;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Contract\TypedHandlerInterface;
use Semitexa\Os\Application\Payload\Request\OsSignUpConfirmPayload;
use Semitexa\Os\Application\Resource\Response\OsSignUpResource;
use Semitexa\Platform\User\Application\Service\SignUpService;

/**
 * The page the mailed link opens: one button in the browser the person signed
 * up in, the password as well in any other. Opening the link (a mail scanner
 * does) uses nothing up.
 */
#[AsPayloadHandler(payload: OsSignUpConfirmPayload::class, resource: OsSignUpResource::class)]
final class OsSignUpConfirmHandler extends OsSignUpPages implements TypedHandlerInterface
{
    #[InjectAsReadonly]
    protected SignUpService $signUp;

    public function handle(OsSignUpConfirmPayload $payload, OsSignUpResource $resource): OsSignUpResource
    {
        if (!$this->registration->isOpen() || $payload->getToken() === '') {
            return $this->closed($resource);
        }
        if (!$this->signUp->isLive($payload->getToken(), $this->registration->site())) {
            return $this->deadLink($resource);
        }

        return $this->page($resource, OsSignUpResource::CONFIRM, $this->registration->confirmPath())
            ->withToken($payload->getToken(), !SignUpService::isOfBrowser($payload->getToken(), $this->browser()->secret()))
            ->withSignUp($this->registration->signUpPath());
    }
}
