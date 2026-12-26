<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Payload\Request;

use Semitexa\Authorization\Attribute\AsProtectedPayload;
use Semitexa\Core\Contract\ValidatablePayloadInterface;
use Semitexa\Os\Application\Resource\Response\ProvidersAppResource;
use Semitexa\Os\Domain\Contract\OsOperatorSurfaceInterface;

/** The window of the connections to model providers. */
#[AsProtectedPayload(
    path: '/os/app/providers',
    methods: ['GET'],
    responseWith: ProvidersAppResource::class,
)]
final class ProvidersAppPayload implements ValidatablePayloadInterface, OsOperatorSurfaceInterface
{
    /** @return array<string, list<string>> */
    public function validate(): array
    {
        return [];
    }
}
