<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Payload\Request;

use Semitexa\Core\Attribute\AsPublicPayload;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Ssr\Application\Service\Seo\Sitemap\NotInSitemap;

/** Off to a provider, to sign in to the console or, signed in already, to add it as a way to. Public: most have no account here yet. */
#[NotInSitemap]
#[AsPublicPayload(
    path: '/os/sign-in/{provider}',
    methods: ['GET'],
    responseWith: ResourceResponse::class,
)]
final class OsExternalSignInPayload
{
    private string $provider = '';

    /** Where the visitor was heading when the sign-in page interrupted them. */
    private string $next = '';

    /** The signed-in person adds a way to sign in. */
    private bool $connect = false;

    public function getProvider(): string
    {
        return $this->provider;
    }

    public function setProvider(string $provider): void
    {
        $this->provider = $provider;
    }

    public function getNext(): string
    {
        return $this->next;
    }

    public function setNext(string $next): void
    {
        $this->next = $next;
    }

    public function isConnect(): bool
    {
        return $this->connect;
    }

    public function setConnect(bool $connect): void
    {
        $this->connect = $connect;
    }
}
