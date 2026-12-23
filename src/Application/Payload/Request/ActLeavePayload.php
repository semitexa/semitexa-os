<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Payload\Request;

use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Core\Attribute\AsPublicPayload;
use Semitexa\Ssr\Application\Service\Seo\Sitemap\NotInSitemap;

/** The way back from acting as a user. Public like signing out: it works when the act is already over. */
#[NotInSitemap]
#[AsPublicPayload(
    path: self::PATH,
    methods: ['POST'],
    responseWith: ResourceResponse::class,
    consumes: ['application/x-www-form-urlencoded'],
)]
final class ActLeavePayload
{
    public const string PATH = '/os/act/leave';
}
