<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Service;

use Semitexa\Core\Attribute\AsService;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Llm\Application\Service\LlmProviderResolver;
use Semitexa\Llm\Domain\Model\LlmProviderType;
use Semitexa\Os\Domain\Model\ModelConnection;
use Semitexa\Platform\User\Domain\Contract\PlatformUserRepositoryInterface;

/**
 * What the AI providers window is told of the connections. Of a key only that there is one, since when and from whom.
 *
 * @phpstan-type Shown array{id: string, revision: int, name: string, provider: string, title: string, address: string, models: non-empty-list<string>, inUse: bool, hasKey: bool, key: string, broken: bool}
 */
#[AsService]
final class ModelConnectionsView
{
    #[InjectAsReadonly]
    protected ModelConnectionDesk $desk;

    #[InjectAsReadonly]
    protected StoredModelConnections $source;

    #[InjectAsReadonly]
    protected LlmProviderResolver $providers;

    #[InjectAsReadonly]
    protected PlatformUserRepositoryInterface $users;

    /** @return list<LlmProviderType> what a connection can be made to */
    public function types(): array
    {
        return $this->providers->types();
    }

    /** @return list<Shown> the one in use first */
    public function connections(OsWords $words): array
    {
        $types = array_column($this->types(), null, 'name');
        $names = [];
        $shown = [];
        foreach ($this->desk->all() as $i => $connection) {
            $type = $types[$connection->getProvider()] ?? null;
            $names[$connection->getKeySetBy()] ??= $this->nameOf($connection->getKeySetBy());
            $opens = !$connection->hasKey() || $this->source->key($connection) !== null;
            $shown[] = [
                'id' => $connection->getId(),
                'revision' => $connection->getRevision(),
                'name' => $connection->getName(),
                'provider' => $connection->getProvider(),
                'title' => $type->title ?? $connection->getProvider(),
                'address' => $connection->getAddress(),
                'models' => $connection->getModels(),
                'inUse' => $i === 0,
                'hasKey' => $connection->hasKey(),
                'key' => $opens ? self::keySaid($connection, $names[$connection->getKeySetBy()], $words) : $words->say('os.providers.refused.key-does-not-open'),
                'broken' => !$opens,
            ];
        }

        return $shown;
    }

    private static function keySaid(ModelConnection $connection, string $by, OsWords $words): string
    {
        $at = $connection->getKeySetAt();
        if (!$connection->hasKey() || $at === null) {
            return $words->say('os.providers.key-none');
        }
        $at = $words->when($at);

        return $by === '' ? $words->say('os.providers.key-set', ['at' => $at]) : $words->say('os.providers.key-set-by', ['at' => $at, 'who' => $by]);
    }

    /** '' for nobody, and for an account that is gone. */
    private function nameOf(string $account): string
    {
        return $account === '' ? '' : ($this->users->findById($account)?->getDisplayName() ?? '');
    }
}
