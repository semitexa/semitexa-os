<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Payload\Request;

use Semitexa\Core\Attribute\AsPublicPayload;
use Semitexa\Os\Application\Resource\Response\OsSignUpResource;
use Semitexa\Ssr\Application\Service\Seo\Sitemap\NotInSitemap;

/**
 * The confirmation, submitted: the link's token and the password signed up with.
 *
 * Public: the visitor has no account yet. Answers 404 while the site has not
 * opened registration (OsRegistration).
 */
#[NotInSitemap]
#[AsPublicPayload(
    path: 'env::SEMITEXA_OS_SIGNUP_CONFIRM_PATH::/os/signup/confirm',
    methods: ['POST'],
    responseWith: OsSignUpResource::class,
    consumes: ['application/x-www-form-urlencoded'],
)]
final class OsSignUpConfirmSubmitPayload
{
    private string $token = '';

    public function getToken(): string
    {
        return $this->token;
    }

    public function setToken(#[\SensitiveParameter] string $token): void
    {
        $this->token = $token;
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
