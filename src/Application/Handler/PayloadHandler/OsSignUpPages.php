<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Handler\PayloadHandler;

use Semitexa\Core\Attribute\InjectAsMutable;
use Semitexa\Core\Cookie\CookieJarInterface;
use Semitexa\Os\Application\Resource\Response\OsSignUpResource;
use Semitexa\Os\Application\Service\OsExternalSignIn;
use Semitexa\Os\Application\Service\OsRegistration;
use Semitexa\Os\Application\Service\OsSignUpBrowser;
use Semitexa\Os\Application\Service\OsWords;

/**
 * What the four sign-up handlers share: the page while registration is
 * closed (404), and the page itself.
 */
abstract class OsSignUpPages extends OsVisitorForms
{
    /** Mutable: it reads the request's host. */
    #[InjectAsMutable]
    protected OsRegistration $registration;

    #[InjectAsMutable]
    protected CookieJarInterface $cookies;

    /** Unset where the handler is built by hand (tests): no button of a provider then. */
    #[InjectAsMutable]
    protected OsExternalSignIn $external;

    /** The answer while this site has not opened registration: no page, as if there were none. */
    protected function closed(OsSignUpResource $resource): OsSignUpResource
    {
        $resource->setStatusCode(404);
        $resource->setHeader('Cache-Control', 'no-store');

        // No form, so no token: a probe of a closed site opens no session.
        return $resource
            ->withStep('closed', '', '', $this->policy->loginPath())
            ->withError(null);
    }

    /**
     * @param string|null $error the key of what is wrong
     * @param array<string, string|int> $params
     */
    protected function page(OsSignUpResource $resource, string $step, string $action, ?string $error = null, array $params = []): OsSignUpResource
    {
        $words = OsWords::ofVisitor();
        // In the reader's language, with what they typed or the link's token in it.
        $resource->setHeader('Cache-Control', 'no-store');

        return $resource
            ->withStep($step, $action, $this->csrfToken(), $this->policy->loginPath(), $words)
            ->withProviders($step === OsSignUpResource::FORM && isset($this->external) ? $this->external->buttons($words) : [])
            ->withError($error === null ? null : $words->say($error, $params));
    }

    /**
     * For whoever brings a link that confirms nothing: the sign-up form again. Also where somebody is signed in:
     * led to the console, a person could take another's account, left open in this browser, for their own.
     */
    protected function deadLink(OsSignUpResource $resource): OsSignUpResource
    {
        return $this
            ->page($resource, OsSignUpResource::FORM, $this->registration->signUpPath(), 'os.login.signup.refused.dead-link')
            ->withTyped('', '');
    }

    /**
     * Whether the browser itself says that the form was sent from this host. One that says nothing (an old one,
     * or a proxy takes the header away) may sign up, and gets no link bound to it: that could be a sign-up of
     * the sender's. Over plain http, on a development host, no browser says it.
     */
    protected function saysItIsFromHere(): bool
    {
        return $this->registration->isLinkPlainHttp() || $this->request->getHeader('Sec-Fetch-Site') === 'same-origin';
    }

    protected function browser(): OsSignUpBrowser
    {
        return new OsSignUpBrowser($this->cookies, $this->registration->isLinkPlainHttp());
    }
}
