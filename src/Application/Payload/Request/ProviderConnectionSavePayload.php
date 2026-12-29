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
 * Add a connection to a model provider, or change one. The key comes here and goes nowhere but to its provider and,
 * sealed, to the table: no answer, page, log or journal holds it.
 */
#[RateLimit(60, 3600, by: RateLimitKey::User)]
#[PartOfApp(ProvidersSkill::class)]
#[AsProtectedPayload(
    path: '/os/app/providers/save',
    methods: ['POST'],
    responseWith: ResourceResponse::class,
    consumes: ['application/json'],
    produces: ['application/json'],
)]
final class ProviderConnectionSavePayload implements ValidatablePayloadInterface, OsOperatorSurfaceInterface
{
    public const int NAME_MAX = 60;

    /** Each one is asked for at its provider before the connection is stored. */
    public const int MODELS_MAX = 10;

    /** What can be a key: it goes out in a header. */
    public const string A_KEY = '/^[\x21-\x7E]{1,1000}$/D';

    private string $id = '';

    private int $revision = 0;

    private string $name = '';

    private string $provider = '';

    private string $address = '';

    /** @var list<string> */
    private array $models = [];

    private string $apiKey = '';

    /** @var array<string, string> */
    private array $routes = [];

    /** @return array<string, list<string>> */
    public function validate(): array
    {
        $refused = [];
        if ($this->name === '') {
            $refused[] = [Refusal::NoName, []];
        } elseif (mb_strlen($this->name) > self::NAME_MAX) {
            $refused[] = [Refusal::LongName, ['max' => self::NAME_MAX]];
        }
        if ($this->models === []) {
            $refused[] = [Refusal::NoModel, []];
        } elseif (count($this->models) > self::MODELS_MAX) {
            $refused[] = [Refusal::TooManyModels, ['max' => self::MODELS_MAX]];
        }
        foreach ($this->models as $model) {
            if (preg_match('/^[\x21-\x7E]{1,100}$/D', $model) !== 1) {
                $refused[] = [Refusal::NotAModel, ['model' => mb_substr($model, 0, 40)]];
                break;
            }
        }
        // Whatever is wrong with it, nothing of it is said back.
        if ($this->apiKey !== '' && preg_match(self::A_KEY, $this->apiKey) !== 1) {
            $refused[] = [Refusal::NotAKey, []];
        }

        $errors = [];
        foreach ($refused as [$refusal, $params]) {
            $errors[$refusal->field()] ??= [OsWords::ofConsole()->say('os.providers.refused.' . $refusal->value, $params)];
        }

        return $errors;
    }

    /** What is asked for: under no id a new connection, else the stored one as its author saw it. */
    public function wanted(): ModelConnection
    {
        return new ModelConnection(
            id: $this->id,
            site: ModelConnections::PLATFORM,
            name: $this->name,
            provider: $this->provider,
            address: $this->address,
            models: $this->models === [] ? [''] : $this->models,
            revision: $this->revision,
        );
    }

    /** '' = the stored one stays. */
    public function getApiKey(): string
    {
        return $this->apiKey;
    }

    /** @return array<string, string> of a task that is not in it nothing is said */
    public function getRoutes(): array
    {
        return $this->routes;
    }

    public function setId(string $id): void
    {
        $this->id = trim($id);
    }

    public function setRevision(int $revision): void
    {
        $this->revision = $revision;
    }

    public function setName(string $name): void
    {
        $this->name = trim($name);
    }

    public function setProvider(string $provider): void
    {
        $this->provider = trim($provider);
    }

    public function setAddress(string $address): void
    {
        $this->address = trim($address);
    }

    /** One to a line, the main one first. */
    public function setModels(string $models): void
    {
        $this->models = array_values(array_unique(array_filter(array_map(trim(...), preg_split('/[\r\n,]+/', $models) ?: []), static fn (string $model): bool => $model !== '')));
    }

    /** @param array<array-key, mixed> $routes the route a task asks by => one of the models, '' for the main one */
    public function setRoutes(array $routes): void
    {
        $this->routes = [];
        foreach ($routes as $route => $model) {
            if (is_string($route) && is_string($model)) {
                $this->routes[$route] = trim($model);
            }
        }
    }

    public function setApiKey(#[\SensitiveParameter] string $apiKey): void
    {
        $this->apiKey = trim($apiKey);
    }
}
