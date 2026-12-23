<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Handler\PayloadHandler;

use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Core\Attribute\AsPayloadHandler;
use Semitexa\Core\Attribute\InjectAsMutable;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Contract\TypedHandlerInterface;
use Semitexa\Core\Http\HttpStatus;
use Semitexa\Core\Request;
use Semitexa\Core\Session\SessionInterface;
use Semitexa\Os\Application\Payload\Request\ActEnterPayload;
use Semitexa\Os\Application\Service\OsActBanner;
use Semitexa\Os\Application\Service\OsAdminSession;
use Semitexa\Os\Application\Service\OsAuthPolicy;
use Semitexa\Os\Application\Service\OsClientLabel;
use Semitexa\Os\Application\Service\OsSiteAddress;
use Semitexa\Platform\User\Application\Service\ActingAsUser;

/** Follows the one-time link: this session acts as the user from here on, and the console opens. */
#[AsPayloadHandler(payload: ActEnterPayload::class, resource: ResourceResponse::class)]
final class ActEnterHandler implements TypedHandlerInterface
{
    #[InjectAsMutable]
    protected SessionInterface $session;

    #[InjectAsReadonly]
    protected OsAdminSession $admins;

    #[InjectAsReadonly]
    protected OsAuthPolicy $policy;

    #[InjectAsReadonly]
    protected ActingAsUser $acts;

    #[InjectAsReadonly]
    protected OsSiteAddress $sites;

    #[InjectAsMutable]
    protected Request $request;

    public function handle(ActEnterPayload $payload, ResourceResponse $resource): ResourceResponse
    {
        $resource->setHeader('Cache-Control', 'no-store');
        $resource->setHeader('Referrer-Policy', 'no-referrer');
        if ($payload->getLink() === '') {
            return $resource->setRedirect($this->policy->shellPath(), HttpStatus::SeeOther->value);
        }
        if (isset($this->session)) {
            $this->admins->assertActReadable($this->session);
        }
        $client = OsClientLabel::of(isset($this->request) ? $this->request->getHeader('User-Agent') : null);
        $handle = isset($this->session) ? $this->acts->accept($payload->getLink(), $this->sites->here(), $client, new \DateTimeImmutable()) : null;
        if ($handle === null) {
            // Said in a dialog of the desktop the owner came from: this site may have nobody signed in.
            return $resource->setRedirect((string) $this->sites->of($payload->getFrom()) . $this->policy->shellPath() . '?' . OsActBanner::LATE, HttpStatus::SeeOther->value);
        }
        $this->admins->actUnder($this->session, $handle, $payload->getFrom());

        return $resource->setRedirect($this->policy->shellPath(), HttpStatus::SeeOther->value);
    }
}
