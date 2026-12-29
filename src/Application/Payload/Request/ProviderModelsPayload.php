<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Payload\Request;

use Semitexa\Authorization\Attribute\AsProtectedPayload;
use Semitexa\Core\Attribute\RateLimit;
use Semitexa\Core\Contract\ValidatablePayloadInterface;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Core\RateLimit\RateLimitKey;
use Semitexa\Core\Tool\PartOfApp;
use Semitexa\Os\Application\Service\ModelConnections;
use Semitexa\Os\Application\Service\OsWords;
use Semitexa\Os\Application\Service\ProvidersSkill;
use Semitexa\Os\Domain\Contract\OsOperatorSurfaceInterface;
use Semitexa\Os\Domain\Enum\ModelConnectionRefusal as Refusal;
use Semitexa\Os\Domain\Model\ModelConnection;

/**
 * Which models a provider has for a key, asked while the form of a connection is filled in. Nothing is stored, and the
 * key goes nowhere but to its provider: no answer, page, log or journal holds it.
 */
#[RateLimit(120, 3600, by: RateLimitKey::User)]
#[PartOfApp(ProvidersSkill::class)]
#[AsProtectedPayload(
    path: '/os/app/providers/models',
    methods: ['POST'],
    responseWith: ResourceResponse::class,
    consumes: ['application/json'],
    produces: ['application/json'],
)]
final class ProviderModelsPayload implements ValidatablePayloadInterface, OsOperatorSurfaceInterface
{
    private string $id = '';

    private int $revision = 0;

    private string $provider = '';

    private string $address = '';

    private string $apiKey = '';

    /** @return array<string, list<string>> */
    public function validate(): array
    {
        // Whatever is wrong with it, nothing of it is said back.
        return $this->apiKey === '' || preg_match(ProviderConnectionSavePayload::A_KEY, $this->apiKey) === 1
            ? []
            : [Refusal::NotAKey->field() => [OsWords::ofConsole()->say('os.providers.refused.' . Refusal::NotAKey->value)]];
    }

    /** The connection as it is typed so far: under no id a new one, else the stored one as its author saw it. */
    public function wanted(): ModelConnection
    {
        return new ModelConnection(id: $this->id, site: ModelConnections::PLATFORM, name: '', provider: $this->provider, address: $this->address, models: [''], revision: $this->revision);
    }

    /** '' = the stored one. */
    public function getApiKey(): string
    {
        return $this->apiKey;
    }

    public function setId(string $id): void
    {
        $this->id = trim($id);
    }

    public function setRevision(int $revision): void
    {
        $this->revision = $revision;
    }

    public function setProvider(string $provider): void
    {
        $this->provider = trim($provider);
    }

    public function setAddress(string $address): void
    {
        $this->address = trim($address);
    }

    public function setApiKey(#[\SensitiveParameter] string $apiKey): void
    {
        $this->apiKey = trim($apiKey);
    }
}
