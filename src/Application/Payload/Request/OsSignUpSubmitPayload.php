<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Payload\Request;

use Semitexa\Core\Attribute\AsPublicPayload;
use Semitexa\Os\Application\Resource\Response\OsSignUpResource;
use Semitexa\Ssr\Application\Service\Seo\Sitemap\NotInSitemap;

/**
 * The sign-up form, submitted. The password travels in a form POST so the
 * browser's password manager recognises the flow.
 *
 * Public: the visitor has no account yet. Answers 404 while the site has not
 * opened registration (OsRegistration).
 */
#[NotInSitemap]
#[AsPublicPayload(
    path: 'env::SEMITEXA_OS_SIGNUP_PATH::/os/signup',
    methods: ['POST'],
    responseWith: OsSignUpResource::class,
    consumes: ['application/x-www-form-urlencoded'],
)]
final class OsSignUpSubmitPayload
{
    private string $name = '';

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): void
    {
        $this->name = $name;
    }

    private string $email = '';

    public function getEmail(): string
    {
        return $this->email;
    }

    public function setEmail(string $email): void
    {
        $this->email = $email;
    }

    private string $password = '';

    public function getPassword(): string
    {
        return $this->password;
    }

    public function setPassword(#[\SensitiveParameter] string $password): void
    {
        $this->password = $password;
    }

    private string $passwordConfirm = '';

    public function getPasswordConfirm(): string
    {
        return $this->passwordConfirm;
    }

    public function setPasswordConfirm(#[\SensitiveParameter] string $passwordConfirm): void
    {
        $this->passwordConfirm = $passwordConfirm;
    }

    private string $csrfToken = '';

    public function getCsrfToken(): string
    {
        return $this->csrfToken;
    }

    public function setCsrfToken(string $csrfToken): void
    {
        $this->csrfToken = $csrfToken;
    }
}
