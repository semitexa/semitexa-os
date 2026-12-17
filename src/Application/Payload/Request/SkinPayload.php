<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Payload\Request;

use Semitexa\Authorization\Attribute\AsProtectedPayload;
use Semitexa\Os\Domain\Contract\OsContentSurfaceInterface;
use Semitexa\Os\Domain\Contract\OsMemberSurfaceInterface;
use Semitexa\Core\Http\Response\ResourceResponse;

/**
 * The active OS skin as a `:root{}` override, polled by the shell and injected
 * live. Empty `css` = the default (navy/cyan) look.
 *
 * A member's too (tk-osbase-product-branding): it answers with their own skin, or the look the
 * site's staff shared for everyone, which carries colours only, never its author's label.
 */
#[AsProtectedPayload(
    path: '/os/skin',
    methods: ['GET'],
    responseWith: ResourceResponse::class,
    produces: ['application/json'],
)]
final class SkinPayload implements OsContentSurfaceInterface, OsMemberSurfaceInterface
{
}
