<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Handler\PayloadHandler;

use Semitexa\Auth\Application\Service\ExternalSignIn;
use Semitexa\Auth\Domain\Exception\ExternalSignInException;
use Semitexa\Core\Attribute\AsPayloadHandler;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Contract\TypedHandlerInterface;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Core\Locale\LocaleSwitch;
use Semitexa\Locale\Context\LocaleContextStore;
use Semitexa\Os\Application\Payload\Request\OsExternalSignInPayload;
use Semitexa\Os\Application\Payload\Session\OsExternalSignInSegment;
use Semitexa\Os\Application\Service\OsLanguages;

/** A button of the sign-in page or of Settings: the browser is sent off to the provider. */
#[AsPayloadHandler(payload: OsExternalSignInPayload::class, resource: ResourceResponse::class)]
final class OsExternalSignInHandler extends OsExternalSignInPages implements TypedHandlerInterface
{
    /** Starts per client address: [count, seconds]. An office has one. */
    private const array LIMITS = [[30, 600], [300, 86400]];

    #[InjectAsReadonly]
    protected ExternalSignIn $signIn;

    public function handle(OsExternalSignInPayload $payload, ResourceResponse $resource): ResourceResponse
    {
        // From another site it is not what the person chose here; the page it opens lets them.
        if (LocaleSwitch::startedElsewhere($this->request->getHeader('Sec-Fetch-Site'))) {
            return $this->to($resource, $this->policy->loginPath());
        }
        $user = $payload->isConnect() ? $this->themselves() : null;
        if ($payload->isConnect() && $user === null) {
            return $this->to($resource, $this->policy->shellPath());
        }
        $callback = $this->external->callback($payload->getProvider());
        if ($callback === null) {
            return $this->back($resource, 'unavailable', $user !== null);
        }
        if ($this->limit('os-external-sign-in', self::LIMITS) !== null) {
            return $this->back($resource, 'too-many', $user !== null);
        }
        try {
            $away = $this->signIn->begin($this->session, $payload->getProvider(), $callback);
        } catch (ExternalSignInException $e) {
            return $this->back($resource, $e->why->value, $user !== null);
        }
        $this->session->setPayload(OsExternalSignInSegment::of(
            $user?->getId() ?? '',
            $payload->getNext() === '' ? '' : $this->policy->safeReturnPath($payload->getNext()),
            LocaleContextStore::getLocale(),
            $this->session->getPayload(OsExternalSignInSegment::class)->getAfterwards(),
            OsLanguages::ofVisitor($this->request),
        ));
        $resource->setHeader('Cache-Control', 'no-store');

        return $resource->setExternalRedirect($away);
    }
}
