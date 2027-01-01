<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Resource\Response;

use Semitexa\Core\Attribute\AsResource;
use Semitexa\Core\Contract\ResourceInterface;
use Semitexa\Os\Application\Service\OsWords;
use Semitexa\Ssr\Application\Service\Http\Response\HtmlResponse;

/**
 * The sign-up pages: the form, "check your mail", the confirmation form the
 * mailed link opens, and "your account is ready". As austere as the sign-in
 * page, and for the same reason: nothing the console knows belongs here.
 */
#[AsResource(handle: 'os-signup', template: '@project-layouts-Os/signup.html.twig')]
final class OsSignUpResource extends HtmlResponse implements ResourceInterface
{
    public const string FORM = 'form';
    public const string SENT = 'sent';
    public const string CONFIRM = 'confirm';
    public const string DONE = 'done';

    /** @param OsWords|null $words what the page says; without them, in the language of its address */
    public function withStep(string $step, string $action, string $csrfToken, string $loginPath, ?OsWords $words = null): static
    {
        $words ??= OsWords::ofVisitor();

        return $this
            ->with('words', $words->under('os.login.'))
            ->with('lang', $words->lang())
            ->with('step', $step)
            ->with('action', $action)
            ->with('csrfToken', $csrfToken)
            ->with('loginPath', $loginPath);
    }

    /** @param list<array{says: string, path: string}> $buttons the providers to sign up through */
    public function withProviders(array $buttons): static
    {
        return $this->with('providers', $buttons);
    }

    /** What the visitor typed, so a refused form does not make them retype it (never the password). */
    public function withTyped(string $name, string $email): static
    {
        return $this->with('name', $name)->with('email', $email);
    }

    /**
     * The link's token, carried by the confirmation form, and whether the form has to ask for the password:
     * not in the browser the person signed up in. Once the mail is on its way: whether it will be asked for.
     */
    public function withToken(#[\SensitiveParameter] string $token, bool $passwordAsked = true): static
    {
        return $this->with('token', $token)->with('passwordAsked', $passwordAsked);
    }

    /** Where a person goes whose address somebody else signed up with in this browser. */
    public function withSignUp(string $path): static
    {
        return $this->with('signUpPath', $path);
    }

    public function withError(?string $error): static
    {
        return $this->with('error', $error);
    }

    public function withBranding(string $title): static
    {
        return $this->with('brandTitle', $title);
    }
}
