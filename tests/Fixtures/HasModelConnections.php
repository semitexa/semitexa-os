<?php

declare(strict_types=1);

namespace Semitexa\Os\Tests\Fixtures;

use Semitexa\Core\Discovery\ClassDiscovery;
use Semitexa\Core\Http\Client\FakeHttpClient;
use Semitexa\Core\Http\Client\HttpResponse;
use Semitexa\Core\Tenant\DefaultTenantContext;
use Semitexa\Core\Tenant\Layer\OrganizationValue;
use Semitexa\Core\Tenant\TenantContextStoreInterface;
use Semitexa\Llm\Application\Service\AnthropicProvider;
use Semitexa\Llm\Application\Service\GeminiProvider;
use Semitexa\Llm\Application\Service\LlmProviderRegistry;
use Semitexa\Llm\Application\Service\LlmProviderResolver;
use Semitexa\Llm\Application\Service\LlmRoutes;
use Semitexa\Llm\Application\Service\LocalOllamaProvider;
use Semitexa\Llm\Application\Service\OpenAiCompatibleProvider;
use Semitexa\Llm\Application\Service\ProviderModels;
use Semitexa\Llm\Application\Service\RemoteOllamaProvider;
use Semitexa\Orm\Domain\Model\ConnectionConfig;
use Semitexa\Orm\OrmManager;
use Semitexa\Os\Application\Service\ModelConnectionDesk;
use Semitexa\Os\Application\Service\ModelConnections;
use Semitexa\Os\Application\Service\ModelKeys;
use Semitexa\Os\Application\Service\StoredModelConnections;
use Semitexa\Testing\Traits\BuildsContainerManagedObjects;

/** The console's connections to model providers over a database in memory. The providers are played: $http holds what they were asked. */
trait HasModelConnections
{
    use BuildsContainerManagedObjects;

    private const string KEY_OF_SETTINGS = 'made-up-key-of-the-settings';

    private const string TABLE = 'CREATE TABLE os_model_connection (id VARCHAR(36) PRIMARY KEY, tenant_id VARCHAR(64) NOT NULL, name VARCHAR(60) NOT NULL, provider VARCHAR(32) NOT NULL,'
        . ' address VARCHAR(255) NOT NULL, models TEXT NOT NULL, sealed_key TEXT NOT NULL, sealed_with VARCHAR(16) NOT NULL, key_set_at TEXT, key_set_by VARCHAR(64) NOT NULL, chosen_at INTEGER NOT NULL, revision INTEGER NOT NULL, routes TEXT)';

    private OrmManager $orm;

    private FakeHttpClient $http;

    private ModelConnections $stored;

    private StoredModelConnections $source;

    private LlmProviderResolver $models;

    /** @var array<string, string> the routes this server's code asks by; [] = they cannot be looked for */
    private array $tasks = ['chat' => 'The chat', 'seo' => 'Texts for search engines'];

    /** @var array<string, string|false> */
    private array $environment = [];

    private function set(string $name, string $value): void
    {
        $this->environment[$name] ??= getenv($name);
        putenv("{$name}={$value}");
    }

    private function restoreEnvironment(): void
    {
        foreach ($this->environment as $name => $value) {
            putenv($value === false ? $name : "{$name}={$value}");
        }
        $this->environment = [];
    }

    private function emptyDatabase(): void
    {
        $this->http = new FakeHttpClient();
        $this->orm = new OrmManager(config: new ConnectionConfig(driver: 'sqlite', sqliteMemory: true));
        $this->orm->getAdapter()->execute(self::TABLE);
    }

    /** Another worker of the same server, serving $site: it has read nothing yet. */
    private function worker(string $site = 'default'): ModelConnectionDesk
    {
        $here = new DefaultTenantContext();
        $here->setLayers(new OrganizationValue($site));
        $tenants = $this->createStub(TenantContextStoreInterface::class);
        $tenants->method('tryGet')->willReturn($here);
        $keys = new ModelKeys();
        $this->stored = (new ModelConnections())->withOrmManager($this->orm);
        $this->source = $this->createWithDependencies(StoredModelConnections::class, ['stored' => $this->stored, 'keys' => $keys, 'tenants' => $tenants]);

        $providers = ['acme' => new AcmeProvider($this->http, self::KEY_OF_SETTINGS)];
        foreach (['local' => LocalOllamaProvider::class, 'remote_ollama' => RemoteOllamaProvider::class, 'gemini' => GeminiProvider::class, 'anthropic' => AnthropicProvider::class, 'openai_compatible' => OpenAiCompatibleProvider::class] as $name => $class) {
            $of = ['http' => $this->http, 'baseUrl' => "https://{$name}.settings.test", 'model' => 'model-of-settings', 'timeout' => 9, 'maxRetries' => 0, 'connectTimeout' => 2];
            $of += match ($class) {
                GeminiProvider::class => ['apiKey' => self::KEY_OF_SETTINGS, 'contextCache' => false],
                AnthropicProvider::class => ['apiKey' => self::KEY_OF_SETTINGS, 'maxTokens' => 2000, 'effort' => ''],
                OpenAiCompatibleProvider::class => ['apiKey' => self::KEY_OF_SETTINGS],
                default => [],
            };
            $providers[$name] = $this->createWithDependencies($class, $of);
        }
        $this->models = $this->createWithDependencies(LlmProviderResolver::class, ['connections' => $this->source, 'providers' => LlmProviderRegistry::of($providers)]);

        return $this->createWithDependencies(ModelConnectionDesk::class, ['stored' => $this->stored, 'source' => $this->source, 'keys' => $keys, 'providers' => $this->models, 'models' => $this->createWithDependencies(ProviderModels::class, ['providers' => LlmProviderRegistry::of($providers)]), 'routes' => $this->routes()]);
    }

    /** What a model can be chosen for: $tasks, and no more of the workspace the test runs in. */
    private function routes(): LlmRoutes
    {
        $routes = $this->createWithDependencies(LlmRoutes::class, ['discovery' => $this->createStub(ClassDiscovery::class)]);
        new \ReflectionProperty($routes, 'titles')->setValue($routes, $this->tasks);

        return $routes;
    }

    /** Every provider knows every model and takes every key from now on, and answers "hi". */
    private function providersAgree(): void
    {
        $this->http = $this->http
            ->when('GET', '#/api/tags$#', HttpResponse::make(200, '{"models":[{"name":"gemma4:e2b"}]}'))
            ->when('GET', '#/models/#', HttpResponse::make(200, '{"name":"models/x","id":"x"}'))
            ->when('POST', '#:generateContent$#', HttpResponse::make(200, '{"candidates":[{"content":{"parts":[{"text":"hi"}]}}]}'))
            ->when('POST', '#/chat/completions$#', HttpResponse::make(200, '{"choices":[{"message":{"content":"hi"},"finish_reason":"stop"}]}'))
            ->when('POST', '#/messages$#', HttpResponse::make(200, '{"content":[{"type":"text","text":"hi"}],"stop_reason":"end_turn"}'));
    }

    /** What $do wrote to the log. */
    private function written(\Closure $do): string
    {
        $log = (string) tempnam(sys_get_temp_dir(), 'log');
        $before = ini_set('error_log', $log);
        try {
            $do();

            return (string) file_get_contents($log);
        } finally {
            ini_set('error_log', (string) $before);
            unlink($log);
        }
    }

    /** @return list<array<string, int|string|null>> the rows as they lie in the database */
    private function rows(): array
    {
        /** @var list<array<string, int|string|null>> $rows */
        $rows = $this->orm->getAdapter()->execute('SELECT * FROM os_model_connection ORDER BY id')->fetchAll();

        return $rows;
    }
}
