<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Handler\PayloadHandler;

use Semitexa\Os\Application\Payload\Session\OsExternalSignInSegment;
use Semitexa\Os\Application\Resource\Response\OsConnectResource;
use Semitexa\Os\Application\Service\OsExternalSignIn;
use Semitexa\Os\Application\Service\OsWords;

/** The page that asks whether the account is theirs, for showing it and for its refusals. */
abstract class OsConnectPage extends OsExternalSignInPages
{
    /**
     * @param ?string $error the key of what is wrong
     * @param array<string, string|int> $params
     * @return ?OsConnectResource null when nothing waits in this browser, or no more
     */
    protected function page(OsConnectResource $resource, ?string $error = null, array $params = []): ?OsConnectResource
    {
        $me = $this->themselves(); // first: a sign-in that has ended takes what waited with it
        $waiting = $this->accounts->waiting($this->session);
        $user = $waiting === null ? null : $this->accounts->waitingFor($waiting);
        if ($waiting === null || $user === null) {
            return null;
        }
        $identity = $waiting->identity;
        $provider = $this->external->offered()[$identity->provider] ?? $identity->provider;
        $words = OsWords::ofVisitor();
        $proven = $this->accounts->isProven($waiting, $me);
        // Whether the account has a password is told to nobody but its owner: anyone else is offered both ways.
        $withPassword = $me?->getId() === $user->getId() ? $user->getPasswordHash() !== '' : null;
        // It names an account, and the browser's Back would show that to whoever sits there next. Nobody may frame its button.
        $resource->setHeader('Cache-Control', 'no-store');
        $resource->setHeader('X-Frame-Options', 'DENY');

        return $resource
            ->withForm($words, $provider, OsExternalSignIn::PATH, $this->csrfToken(), $proven, !$proven && $withPassword !== false)
            ->withAccounts($identity->name === '' ? $identity->email : $identity->name . ' (' . $identity->email . ')', $user->getEmail())
            // This very provider among them: the account may be connected to another name there. Where they were heading goes along.
            ->withProviders($proven || $withPassword === true ? [] : $this->external->buttons($words, $this->heading()))
            ->withError($error === null ? null : $words->say($error, $params));
    }

    /**
     * Where whoever is asked was heading; '' from Settings, and then that is where they go back to. Once nothing waits it
     * is nobody's: the way of somebody whose sign-in has ended is not for whoever sits there next.
     */
    protected function heading(): string
    {
        return $this->accounts->waiting($this->session) === null ? '' : $this->session->getPayload(OsExternalSignInSegment::class)->getAfterwards();
    }
}
