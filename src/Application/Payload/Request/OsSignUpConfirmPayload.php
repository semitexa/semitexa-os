<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Payload\Request;

use Semitexa\Core\Attribute\AsPublicPayload;
use Semitexa\Os\Application\Resource\Response\OsSignUpResource;
use Semitexa\Ssr\Application\Service\Seo\Sitemap\NotInSitemap;

/**
 * The page the mailed link opens: the password typed at sign-up, once more.
 *
 * Public: the visitor has no account yet. Answers 404 while the site has not
 * opened registration (OsRegistration).
 */
#[NotInSitemap]
#[AsPublicPayload(
    path: 'env::SEMITEXA_OS_SIGNUP_CONFIRM_PATH::/os/signup/confirm',
    methods: ['GET'],
    responseWith: OsSignUpResource::class,
)]
final class OsSignUpConfirmPayload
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
}
