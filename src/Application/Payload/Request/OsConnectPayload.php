<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Payload\Request;

use Semitexa\Core\Attribute\AsPublicPayload;
use Semitexa\Os\Application\Resource\Response\OsConnectResource;
use Semitexa\Ssr\Application\Service\Seo\Sitemap\NotInSitemap;

/** "Is this account yours?", before a provider's account is connected to it. Public: whoever is asked may not be signed in. */
#[NotInSitemap]
#[AsPublicPayload(
    path: '/os/sign-in',
    methods: ['GET'],
    responseWith: OsConnectResource::class,
)]
final class OsConnectPayload {}
