<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Payload\Request;

use Semitexa\Core\Attribute\AsPublicPayload;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Ssr\Application\Service\Seo\Sitemap\NotInSitemap;

/** Where a provider sends the browser back to, with its answer in the address. Public: nobody is signed in by it alone. */
#[NotInSitemap]
#[AsPublicPayload(
    path: '/os/sign-in/{provider}/callback',
    methods: ['GET'],
    responseWith: ResourceResponse::class,
)]
final class OsExternalSignInCallbackPayload
{
    private string $provider = '';
    private string $state = '';
    private string $code = '';
    private string $error = '';

    public function getProvider(): string
    {
        return $this->provider;
    }

    public function setProvider(string $provider): void
    {
        $this->provider = $provider;
    }

    public function getState(): string
    {
        return $this->state;
    }

    /**
     * Neither this nor the code is #[\SensitiveParameter]: the hydrator takes a sensitive value from a body only, and
     * the standard has both in the address. The code works once, and only with the secrets this browser's session and
     * the project hold.
     */
    public function setState(string $state): void
    {
        $this->state = $state;
    }

    public function getCode(): string
    {
        return $this->code;
    }

    public function setCode(string $code): void
    {
        $this->code = $code;
    }

    public function getError(): string
    {
        return $this->error;
    }

    public function setError(string $error): void
    {
        $this->error = $error;
    }
}
