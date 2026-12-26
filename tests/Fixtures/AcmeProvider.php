<?php

declare(strict_types=1);

namespace Semitexa\Os\Tests\Fixtures;

use Semitexa\Core\Http\Client\HttpClientInterface;
use Semitexa\Llm\Application\Service\Connection\UsesConnection;
use Semitexa\Llm\Application\Service\Http\ProviderHttp;
use Semitexa\Llm\Domain\Contract\LlmProviderInterface;
use Semitexa\Llm\Domain\Contract\SupportsConnectionsInterface;
use Semitexa\Llm\Domain\Enum\LlmFailure;
use Semitexa\Llm\Domain\Model\LlmProviderType;
use Semitexa\Llm\Domain\Model\LlmRequest;
use Semitexa\Llm\Domain\Model\LlmResponse;

/** A model provider of another package than semitexa/llm. */
final class AcmeProvider implements LlmProviderInterface, SupportsConnectionsInterface
{
    use UsesConnection;

    protected string $baseUrl = 'https://api.acme.test/v1';

    protected string $model = 'medium';

    public function __construct(private readonly HttpClientInterface $http, private readonly string $apiKey) {}

    public static function type(): LlmProviderType
    {
        return new LlmProviderType('acme', 'Acme AI', 'https://api.acme.test/v1', 'medium', needsKey: true);
    }

    public function name(): string
    {
        return 'acme';
    }

    public function baseUrl(): string
    {
        return $this->baseUrl;
    }

    public function model(): string
    {
        return $this->model;
    }

    public function refusal(?string $model = null): ?LlmFailure
    {
        return ProviderHttp::probe($this->http, $this->baseUrl . '/models/' . ($model ?? $this->model), $this->headers(), 'id')['failure'];
    }

    public function complete(LlmRequest $request): LlmResponse
    {
        $answer = ProviderHttp::post($this->http, $this->baseUrl . '/answers', $this->headers(), $request->userMessage, 60, 5, 0);

        return $answer['status'] === 200 ? new LlmResponse($answer['body'], true) : LlmResponse::failed($answer['error'], LlmFailure::fromHttp($answer['status'], '', $answer['body']));
    }

    /** @return array<string, string> */
    private function headers(): array
    {
        return ['x-api-key' => $this->keyOr($this->apiKey)];
    }
}
