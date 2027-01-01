<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Payload\Request;

use Semitexa\Core\Attribute\AsPublicPayload;
use Semitexa\Os\Application\Resource\Response\OsConnectResource;
use Semitexa\Ssr\Application\Service\Seo\Sitemap\NotInSitemap;

/** The answer: yes, with the account's password unless this browser has just signed in to it, or no. */
#[NotInSitemap]
#[AsPublicPayload(
    path: '/os/sign-in',
    methods: ['POST'],
    responseWith: OsConnectResource::class,
    consumes: ['application/x-www-form-urlencoded'],
)]
final class OsConnectSubmitPayload
{
    private string $answer = '';
    private string $password = '';
    private string $csrfToken = '';

    public function isYes(): bool
    {
        return $this->answer === 'yes';
    }

    public function setAnswer(string $answer): void
    {
        $this->answer = $answer;
    }

    public function getPassword(): string
    {
        return $this->password;
    }

    public function setPassword(#[\SensitiveParameter] string $password): void
    {
        $this->password = $password;
    }

    public function getCsrfToken(): string
    {
        return $this->csrfToken;
    }

    public function setCsrfToken(string $csrfToken): void
    {
        $this->csrfToken = $csrfToken;
    }
}
