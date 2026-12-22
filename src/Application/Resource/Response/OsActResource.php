<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Resource\Response;

use Semitexa\Core\Attribute\AsResource;
use Semitexa\Core\Contract\ResourceInterface;
use Semitexa\Ssr\Application\Service\Http\Response\HtmlResponse;

/** A short page of the way in or out of acting as a user, when there is nowhere to redirect. */
#[AsResource(handle: 'os-act', template: '@project-layouts-Os/act.html.twig')]
final class OsActResource extends HtmlResponse implements ResourceInterface
{
    public function saying(string $heading, string $text): static
    {
        return $this->with('heading', $heading)->with('text', $text);
    }
}
