<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Payload\Request;

use Semitexa\Core\Attribute\AsPublicPayload;
use Semitexa\Os\Application\Resource\Response\OsSignUpResource;
use Semitexa\Ssr\Application\Service\Seo\Sitemap\NotInSitemap;

/**
 * The sign-up form.
 *
 * Public: the visitor has no account yet. Answers 404 while the site has not
 * opened registration (OsRegistration).
 */
// verify:accept-not-found the sign-up page answers 404 until the site opens registration
#[NotInSitemap]
#[AsPublicPayload(
    path: 'env::SEMITEXA_OS_SIGNUP_PATH::/os/signup',
    methods: ['GET'],
    responseWith: OsSignUpResource::class,
)]
final class OsSignUpPayload
{
}
