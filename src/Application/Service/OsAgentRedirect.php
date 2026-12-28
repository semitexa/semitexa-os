<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Service;

use Semitexa\Core\Http\HttpStatus;
use Semitexa\Core\Http\Response\ResourceResponse;

/** Sends the browser on when an application asked to work as somebody: to the application, or to the desktop. */
final class OsAgentRedirect
{
    /**
     * @param ?string $client  the application's address: one it registered, compared whole by
     *                         {@see \Semitexa\Api\Application\Service\OAuth\OAuthAuthorizeRequestValidator}; null when there is none to go to
     * @param string  $desktop where the desktop opens, a path of this site
     */
    public static function send(ResourceResponse $resource, ?string $client, string $desktop): ResourceResponse
    {
        $resource
            ->setHeader('Cache-Control', 'no-store')
            ->setHeader('Referrer-Policy', 'no-referrer');
        if ($client === null) {
            return $resource->setRedirect($desktop, HttpStatus::SeeOther->value);
        }

        // Not setRedirect(): it keeps a visitor on this site, so `https://claude.ai/…` went out as
        // `/` and no application on the web ever got its answer.
        return $resource
            ->setHeader('Location', $client)
            ->setStatusCode(HttpStatus::SeeOther->value);
    }
}
