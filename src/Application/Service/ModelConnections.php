<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Service;

use Semitexa\Core\Attribute\AsService;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Attribute\WorkerState;
use Semitexa\Orm\Application\Service\OrmBackedStore;
use Semitexa\Orm\Exception\StaleAggregateException;
use Semitexa\Orm\OrmManager;
use Semitexa\Orm\Query\Direction;
use Semitexa\Orm\Query\Operator;
use Semitexa\Orm\Query\ResourceModelQuery;
use Semitexa\Orm\Repository\DomainRepository;
use Semitexa\Os\Application\Db\MySQL\Model\ModelConnectionResource;
use Semitexa\Os\Domain\Model\ModelConnection;
use Semitexa\Platform\User\Application\Service\StoredAppAccess;

/**
 * The connections to model providers kept by the console (os_model_connection).
 *
 * A read that fails is thrown, never taken for "none": whoever asks would go on with another key then. Only a table
 * that is not there yet, before `orm:sync` made it, holds none; one that was there and is gone is a failure too.
 */
#[AsService]
final class ModelConnections
{
    use OrmBackedStore;

    /** The platform's own: every site without a connection of its own is served by them. */
    public const string PLATFORM = '';

    /** How long a worker goes by what it has read: another worker's change is in use here after that. */
    private const float FRESH_FOR_SECONDS = 2.0;

    #[InjectAsReadonly]
    protected OrmManager $orm;

    /** @var array<string, array{list<ModelConnection>, float}> by site */
    #[WorkerState('What serves a site, by its name, for two seconds: a chat asks some twenty times a turn. The keys in it are sealed; entries that are over are dropped at the next read.')]
    private array $read = [];

    #[WorkerState('Whether this worker has seen the table: one that is gone since does not hold "none".')]
    private bool $wasThere = false;

    /**
     * What $site is served by, the one in use first: its own, or the platform's when it has none.
     *
     * @return list<ModelConnection>
     */
    public function serving(string $site): array
    {
        $now = microtime(true);
        $this->read = array_filter($this->read, static fn (array $read): bool => $now - $read[1] < self::FRESH_FOR_SECONDS);
        if (!isset($this->read[$site])) {
            $own = $site === self::PLATFORM ? [] : $this->of($site);
            $this->read[$site] = [$own !== [] ? $own : $this->of(self::PLATFORM), $now];
        }

        return $this->read[$site][0];
    }

    /**
     * Those of $site itself, read now, the one in use first: the last one chosen, else the oldest.
     *
     * @return list<ModelConnection>
     */
    public function of(string $site): array
    {
        return $this->found($this->repository()->query()->where(ModelConnectionResource::column('tenant_id'), Operator::Equals, $site));
    }

    /**
     * The platform's and those of every site: for whoever looks after the installation, nobody is served by them all.
     *
     * @return list<ModelConnection>
     */
    public function everywhere(): array
    {
        return $this->found($this->repository()->query());
    }

    public function find(string $site, string $id): ?ModelConnection
    {
        foreach ($this->of($site) as $connection) {
            if ($connection->getId() === $id) {
                return $connection;
            }
        }

        return null;
    }

    public function add(ModelConnection $connection): void
    {
        $this->repository()->insert($connection);
        $this->read = [];
    }

    /** @throws StaleAggregateException when it has changed since it was read, or is gone */
    public function change(ModelConnection $connection): void
    {
        $this->repository()->update($connection);
        $this->read = [];
    }

    /** @throws StaleAggregateException when it has changed since it was read, or is gone */
    public function remove(ModelConnection $connection): void
    {
        $this->repository()->delete($connection);
        $this->read = [];
    }

    /** The same key under another seal, which is no change of the connection. A key that was changed meanwhile stays as it is. */
    public function sealAnew(ModelConnection $connection, string $sealedKey, string $sealedWith): void
    {
        $this->orm()->getQueryAdapter()->execute(
            'UPDATE os_model_connection SET sealed_key = :sealed_key, sealed_with = :sealed_with WHERE id = :id AND sealed_key = :before',
            ['sealed_key' => $sealedKey, 'sealed_with' => $sealedWith, 'id' => $connection->getId(), 'before' => $connection->getSealedKey()],
        );
        $this->read = [];
    }

    /** @return list<ModelConnection> */
    private function found(ResourceModelQuery $query): array
    {
        try {
            /** @var list<ModelConnection> $connections */
            $connections = $query
                ->orderBy(ModelConnectionResource::column('chosen_at'), Direction::Desc)
                ->orderBy(ModelConnectionResource::column('id'), Direction::Asc)
                ->fetchAllAs(ModelConnection::class, $this->mapperRegistry());
        } catch (\Throwable $e) {
            if (!$this->wasThere && StoredAppAccess::isMissingTable($e)) {
                return [];
            }
            throw $e;
        }
        $this->wasThere = true;

        return $connections;
    }

    private function repository(): DomainRepository
    {
        return $this->domainRepository(ModelConnectionResource::class, ModelConnection::class);
    }
}
