<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Service;

use Semitexa\Core\Attribute\AsService;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Llm\Application\Service\LlmProviderResolver;
use Semitexa\Llm\Application\Service\LlmRoutes;
use Semitexa\Llm\Domain\Enum\LlmFailure;
use Semitexa\Llm\Domain\Model\LlmProviderType;
use Semitexa\Orm\Application\Service\Uuid7;
use Semitexa\Orm\Exception\StaleAggregateException;
use Semitexa\Os\Domain\Enum\ModelConnectionRefusal as Refusal;
use Semitexa\Os\Domain\Exception\ModelConnectionRefusedException;
use Semitexa\Os\Domain\Model\ModelConnection;

/**
 * What the server's owner does with the platform's connections to model providers. A connection is tried with its
 * provider before it is stored or put to use: when the provider refuses it, or does not answer, all stays as it was.
 *
 * Whoever calls this has asked who is calling: a provider is sent a key at the address it is given here.
 */
#[AsService]
final class ModelConnectionDesk
{
    #[InjectAsReadonly]
    protected ModelConnections $stored;

    #[InjectAsReadonly]
    protected StoredModelConnections $source;

    #[InjectAsReadonly]
    protected ModelKeys $keys;

    #[InjectAsReadonly]
    protected LlmProviderResolver $providers;

    #[InjectAsReadonly]
    protected LlmRoutes $routes;

    /** @return list<ModelConnection> the one in use first */
    public function all(): array
    {
        return $this->stored->of(ModelConnections::PLATFORM);
    }

    /**
     * Stores $wanted: a new connection when its id is '', else over the one its author saw ($wanted->getRevision()).
     *
     * @param string $key '' = the stored one stays
     * @param string $by the account that asks; '' = none
     * @param array<string, string> $routes the model of its own a task gets ('' = none, the main one serves it); of a task that is not named it stays as it is
     * @return array{ModelConnection, string} as it is stored, and what was done: added, changed or key_changed
     * @throws ModelConnectionRefusedException
     */
    public function save(ModelConnection $wanted, #[\SensitiveParameter] string $key, string $by, \DateTimeImmutable $now, array $routes = []): array
    {
        $type = $this->type($wanted->getProvider());
        $address = self::address($wanted->getAddress(), $type);
        $before = $wanted->getId() === '' ? null : $this->find($wanted->getId(), $wanted->getRevision());
        $routes = $this->routesOf($routes, $before, $wanted->getModels());
        // The stored key was given for this provider at this address, and is sent nowhere else.
        $keyed = $before !== null && $before->getProvider() === $type->name && $before->getAddress() === $address ? $before : null;
        $key = $type->takesKey() ? $key : '';
        $isNew = $key !== '';
        if (($type->needsKey || $isNew || $keyed?->hasKey()) && $address !== '' && !ModelAddress::takesAKey($address)) {
            throw new ModelConnectionRefusedException(Refusal::KeyOverHttp);
        }
        if (!$isNew) {
            $key = match (true) {
                $keyed !== null => $this->storedKey($keyed, $type),
                $type->needsKey => throw new ModelConnectionRefusedException($before === null ? Refusal::NoKey : Refusal::KeyOfAnotherAddress),
                default => '',
            };
        }

        $next = new ModelConnection(
            id: $before?->getId() ?? Uuid7::generate(),
            site: ModelConnections::PLATFORM,
            name: $wanted->getName(),
            provider: $type->name,
            address: $address,
            models: $wanted->getModels(),
            sealedKey: $isNew ? '' : ($keyed?->getSealedKey() ?? ''),
            sealedWith: $isNew ? '' : ($keyed?->getSealedWith() ?? ''),
            keySetAt: $isNew ? $now : $keyed?->getKeySetAt(),
            keySetBy: $isNew ? $by : ($keyed?->getKeySetBy() ?? ''),
            chosenAt: $before?->getChosenAt() ?? 0,
            revision: $before?->getRevision() ?? 0,
            routes: $routes,
        );
        if ($key !== '') {
            $next = $this->keys->sealedNow($next, $key);
        }
        // Another name, or another of its models for a task, is nothing to ask the provider about.
        if ($isNew || $keyed === null || $keyed->getModels() !== $next->getModels()) {
            $this->tryOut($next, $type, $key);
        }

        if ($before === null) {
            $this->stored->add($next);
        } else {
            $this->unlessChanged(fn () => $this->stored->change($next));
        }

        return [$next, match (true) {
            $before === null => 'added',
            $isNew => 'key_changed',
            default => 'changed',
        }];
    }

    /**
     * @param int|null $revision the one that was seen; null = as it is now, whatever that is
     * @throws ModelConnectionRefusedException when the provider does not take it as it is stored
     */
    public function check(string $id, ?int $revision = null): ModelConnection
    {
        $connection = $this->find($id, $revision);
        $type = $this->type($connection->getProvider());
        $key = $this->storedKey($connection, $type);
        $this->tryOut($connection, $type, $key);

        return $key === '' ? $connection : $this->keys->sealedNow($connection, $key);
    }

    /** Puts it to use, when its provider takes it. @throws ModelConnectionRefusedException */
    public function choose(string $id, int $revision): ModelConnection
    {
        $connection = $this->check($id, $revision);
        $this->unlessChanged(fn () => $this->stored->change($connection->chosen($this->later())));

        return $connection;
    }

    /** @throws ModelConnectionRefusedException */
    public function remove(string $id, int $revision): ModelConnection
    {
        $connection = $this->find($id, $revision);
        $this->unlessChanged(fn () => $this->stored->remove($connection));

        return $connection;
    }

    /** Now, and later than every choice before it, whatever the clock said then. */
    private function later(): int
    {
        $inUse = $this->all()[0] ?? null;

        return max((int) (microtime(true) * 1_000_000), $inUse === null ? 0 : $inUse->getChosenAt() + 1);
    }

    private function find(string $id, ?int $revision = null): ModelConnection
    {
        $connection = $this->stored->find(ModelConnections::PLATFORM, $id) ?? throw new ModelConnectionRefusedException(Refusal::Gone);
        if ($revision !== null && $connection->getRevision() !== $revision) {
            throw new ModelConnectionRefusedException(Refusal::ChangedMeanwhile);
        }

        return $connection;
    }

    private function unlessChanged(\Closure $write): void
    {
        try {
            $write();
        } catch (StaleAggregateException) {
            throw new ModelConnectionRefusedException(Refusal::ChangedMeanwhile);
        }
    }

    /**
     * What is said of a task that somebody asks a model for counts; of any other what was chosen stays, while the connection has that model.
     *
     * @param array<string, string> $said
     * @param non-empty-list<string> $models
     * @return array<string, string>
     */
    private function routesOf(array $said, ?ModelConnection $before, array $models): array
    {
        $said = array_intersect_key($said, $this->routes->titles());
        $routes = array_filter($said, static fn (string $model): bool => $model !== '');
        foreach (array_diff($routes, $models) as $model) {
            throw new ModelConnectionRefusedException(Refusal::NotOneOfTheModels, ['model' => mb_substr($model, 0, 40)]);
        }

        return $routes + array_diff_key(array_intersect($before?->getRoutes() ?? [], $models), $said);
    }

    /** '' = it has none and does without. */
    private function storedKey(ModelConnection $connection, LlmProviderType $type): string
    {
        if (!$connection->hasKey()) {
            return $type->needsKey ? throw new ModelConnectionRefusedException(Refusal::NoKey) : '';
        }

        return $this->source->key($connection) ?? throw new ModelConnectionRefusedException(Refusal::KeyDoesNotOpen);
    }

    private function tryOut(ModelConnection $connection, LlmProviderType $type, #[\SensitiveParameter] string $key): void
    {
        $refusal = $this->providers->check($this->source->opened($connection, $key === '' ? null : $key));
        if ($refusal === null) {
            return;
        }

        throw new ModelConnectionRefusedException(match (true) {
            $key !== '' || $refusal->failure !== LlmFailure::Unauthorized => Refusal::ofProvider($refusal->failure),
            $type->takesKey() => Refusal::NoKey,
            // As an Ollama server behind a sign-in of its own does.
            default => Refusal::AsksForAKey,
        }, ['model' => $refusal->model]);
    }

    private function type(string $provider): LlmProviderType
    {
        foreach ($this->providers->types() as $type) {
            if ($type->name === $provider) {
                return $type;
            }
        }

        throw new ModelConnectionRefusedException(Refusal::NoSuchProvider);
    }

    /** As it is kept: '' for the provider's own. */
    private static function address(string $address, LlmProviderType $type): string
    {
        if (trim($address) === '') {
            return $type->address !== '' ? '' : throw new ModelConnectionRefusedException(Refusal::NoAddress);
        }
        $address = ModelAddress::normalised($address) ?? throw new ModelConnectionRefusedException(Refusal::NotAnAddress);

        return $address === $type->address ? '' : $address;
    }
}
