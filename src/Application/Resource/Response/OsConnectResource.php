<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Resource\Response;

use Semitexa\Core\Attribute\AsResource;
use Semitexa\Core\Contract\ResourceInterface;
use Semitexa\Os\Application\Service\OsWords;
use Semitexa\Ssr\Application\Service\Http\Response\HtmlResponse;

/** The page that asks before a provider's account is connected to one of this site's: which two they are, and for the proof. */
#[AsResource(handle: 'os-connect', template: '@project-layouts-Os/connect.html.twig')]
final class OsConnectResource extends HtmlResponse implements ResourceInterface
{
    /**
     * @param bool $proven        the yes is enough: they have shown that the account is theirs
     * @param bool $passwordAsked the password is one way to show it
     */
    public function withForm(OsWords $words, string $provider, string $action, string $csrfToken, bool $proven, bool $passwordAsked): static
    {
        return $this
            ->with('words', $words->under('os.login.', ['provider' => $provider]))
            ->with('lang', $words->lang())
            ->with('action', $action)
            ->with('csrfToken', $csrfToken)
            ->with('proven', $proven)
            ->with('passwordAsked', $passwordAsked);
    }

    /** Opened later, again or in another browser: nothing waits here, and the page says so. $goOn leads on, to whoever is signed in as well. */
    public function withNothing(OsWords $words, string $goOn): static
    {
        return $this->with('words', $words->under('os.login.'))->with('lang', $words->lang())->with('goOn', $goOn);
    }

    /** @param string $theirs what the provider calls its account: a name and an address, or the address */
    public function withAccounts(string $theirs, string $here): static
    {
        return $this->with('theirs', $theirs)->with('here', $here);
    }

    /** @param list<array{says: string, path: string}> $buttons other ways to show that the account is theirs */
    public function withProviders(array $buttons): static
    {
        return $this->with('providers', $buttons);
    }

    public function withError(?string $error): static
    {
        return $this->with('error', $error);
    }
}
