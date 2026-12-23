<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Payload\Request;

use Semitexa\Core\Attribute\AsPublicPayload;
use Semitexa\Core\Attribute\RateLimit;
use Semitexa\Os\Application\Resource\Response\OsActResource;
use Semitexa\Ssr\Application\Service\Seo\Sitemap\NotInSitemap;

/**
 * The one-time link an owner follows to the user's site ({@see ActStartPayload}). Public: the
 * link is the proof, works once and for a minute, on that site only.
 */
#[NotInSitemap]
#[RateLimit(30, 60)]
#[AsPublicPayload(
    path: self::PATH,
    methods: ['GET'],
    responseWith: OsActResource::class,
)]
final class ActEnterPayload
{
    public const string PATH = '/os/act';

    private string $link = '';

    private string $from = '';

    public function getLink(): string
    {
        return $this->link;
    }

    /** Not a #[\SensitiveParameter]: those are never read from an address, and this one is spent on arrival. */
    public function setLink(string $link): void
    {
        $this->link = trim($link);
    }

    /** The site the owner came from ('' for the install's own console): a name, never an address to be sent to. */
    public function getFrom(): string
    {
        return $this->from;
    }

    public function setFrom(string $from): void
    {
        $this->from = trim($from);
    }
}
