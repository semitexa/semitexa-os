<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Service;

use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Attribute\SatisfiesServiceContract;
use Semitexa\Core\Attribute\WorkerState;
use Semitexa\Core\Log\FallbackErrorLogger;
use Semitexa\Core\Security\DecryptionException;
use Semitexa\Core\Tenant\TenantContextAccess;
use Semitexa\Core\Tenant\TenantContextStoreInterface;
use Semitexa\Llm\Domain\Contract\LlmConnectionSourceInterface;
use Semitexa\Llm\Domain\Model\LlmConnection;
use Semitexa\Os\Domain\Model\ModelConnection;

/**
 * What the assistant, and every other caller of a model, is served by: the connections of the window "AI providers",
 * the site's own before the platform's, instead of the .env. A key is opened at each use and kept open nowhere.
 */
#[SatisfiesServiceContract(of: LlmConnectionSourceInterface::class)]
final class StoredModelConnections implements LlmConnectionSourceInterface
{
    private const int SAY_EVERY_SECONDS = 60;

    /** @var array<string, int> when it was last written that a key does not open, by the connection's id */
    #[WorkerState('One line a minute about a key that does not open: a chat asks for it some twenty times a turn. Grows by the connections there are.')]
    private array $saidAt = [];

    #[InjectAsReadonly]
    protected ModelConnections $stored;

    #[InjectAsReadonly]
    protected ModelKeys $keys;

    #[InjectAsReadonly(optional: true)]
    protected TenantContextStoreInterface $tenants;

    public function connections(): array
    {
        $site = TenantContextAccess::tenantIdOrDefault(isset($this->tenants) ? $this->tenants->tryGet() : null);

        return array_map(fn (ModelConnection $connection): LlmConnection => $this->opened($connection, $this->key($connection)), $this->stored->serving($site));
    }

    /**
     * $connection as semitexa/llm takes it; also one that is only to be tried. Without its key when that would travel
     * in the open: a rule of ModelAddress that came after the connection was stored holds for it too. One that has a
     * key and cannot use it asks nobody: a service that needs none would answer, and seem to have taken it.
     */
    public function opened(ModelConnection $connection, #[\SensitiveParameter] ?string $key): LlmConnection
    {
        if ($connection->getAddress() !== '' && !ModelAddress::takesAKey($connection->getAddress())) {
            $key = null;
        }

        return new LlmConnection(
            id: $connection->getId(),
            provider: $connection->getProvider(),
            name: $connection->getName(),
            models: $connection->getModels(),
            address: $connection->getAddress(),
            key: $key,
            owner: $connection->getSite() === ModelConnections::PLATFORM ? null : $connection->getSite(),
            revision: (string) $connection->getRevision(),
            routes: $connection->getRoutes(),
            keyIsUnusable: $key === null && $connection->hasKey(),
        );
    }

    /** Null = it has none, or one that does not open. */
    public function key(ModelConnection $connection): ?string
    {
        if (!$connection->hasKey()) {
            return null;
        }
        try {
            $key = $this->keys->open($connection);
        } catch (DecryptionException $e) {
            if (time() - ($this->saidAt[$connection->getId()] ?? 0) >= self::SAY_EVERY_SECONDS) {
                $this->saidAt[$connection->getId()] = time();
                FallbackErrorLogger::log('The key of a connection to a model provider does not open: APP_SECRET is another one', [
                    'connection' => $connection->getName(),
                    'provider' => $connection->getProvider(),
                    'error' => $e->getMessage(),
                ]);
            }

            return null;
        }
        $mark = ModelKeys::mark();
        if ($connection->getSealedWith() !== $mark) {
            $this->sealAnew($connection, $key, $mark);
        }

        return $key;
    }

    /** With the secret in use, so that the one before it can be taken out of APP_SECRET_PREVIOUS. */
    private function sealAnew(ModelConnection $connection, #[\SensitiveParameter] string $key, string $mark): void
    {
        try {
            $this->stored->sealAnew($connection, $this->keys->seal($key, $connection), $mark);
        } catch (\Throwable $e) {
            // The key is open: the call goes on, and the next one tries again.
            FallbackErrorLogger::log('The key of a connection to a model provider could not be sealed anew', ['connection' => $connection->getName(), 'error' => $e->getMessage()]);
        }
    }
}
