<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Payload\Request;

use Semitexa\Core\Attribute\AsPublicPayload;
use Semitexa\Core\Attribute\RateLimit;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Ssr\Application\Service\Seo\Sitemap\NotInSitemap;

/**
 * An application asks to work as the person whose browser this is (OAuth 2.1 §4.1.1, the
 * authorization_endpoint of semitexa/api's metadata). No page of its own: the desktop opens and
 * asks in a dialog, after the sign-in when nobody is signed in. The parameters are read from the
 * request as they came: one given twice or as a list has to be seen as such. Its only answer that
 * is not a redirect is the JSON 404 of an install whose authorization server is off.
 */
#[NotInSitemap]
#[RateLimit(30, 60)]
#[AsPublicPayload(
    path: '/oauth/authorize',
    methods: ['GET'],
    responseWith: ResourceResponse::class,
    produces: ['application/json'],
)]
final class AgentAskPayload {}
