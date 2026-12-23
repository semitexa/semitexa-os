<?php

declare(strict_types=1);

namespace Semitexa\Os\Tests\Integration;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Semitexa\Orm\Domain\Model\ConnectionConfig;
use Semitexa\Orm\OrmManager;
use Semitexa\Os\Application\Update\RepairWeaveGrounding;
use Semitexa\Update\Context\DataPatchContext;

/**
 * The patch joined the table it wrote to, which only MySQL reads: `semitexa update` stopped on it
 * with DB_DRIVER=sqlite. On MySQL the orm:sync'ed tables, inside a transaction rolled back at the end.
 */
final class RepairWeaveGroundingTest extends TestCase
{
    #[Test]
    #[TestWith(['mysql'])]
    #[TestWith(['sqlite'])]
    public function what_the_owner_was_part_of_becomes_related_to_them(string $driver): void
    {
        $orm = $driver === 'mysql' ? new OrmManager() : new OrmManager(config: new ConnectionConfig(driver: 'sqlite', sqliteMemory: true));
        self::assertSame($driver, $orm->getDriver());
        $run = bin2hex(random_bytes(6)) . '-';
        $after = [];
        try {
            if ($driver === 'sqlite') {
                $orm->getAdapter()->execute('CREATE TABLE weave_node (id VARCHAR(36) PRIMARY KEY, tenant_id VARCHAR(64), kind VARCHAR(64) NOT NULL, title TEXT NOT NULL, title_key VARCHAR(191), source VARCHAR(128) NOT NULL, properties_json TEXT NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL)');
                $orm->getAdapter()->execute('CREATE TABLE weave_edge (id VARCHAR(36) PRIMARY KEY, tenant_id VARCHAR(64), from_id VARCHAR(36) NOT NULL, to_id VARCHAR(36) NOT NULL, relation VARCHAR(64) NOT NULL, weight INT NOT NULL, source VARCHAR(128) NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, UNIQUE (tenant_id, from_id, to_id, relation))');
            }
            $orm->getTransactionManager()->run(function () use ($orm, $run, &$after): void {
                $db = $orm->getQueryAdapter();
                $now = gmdate('Y-m-d H:i:s');
                foreach (['me' => '{"is_self":true}', 'guitar' => '{}', 'olena' => '{"is_self":false}', 'folder' => '{}'] as $id => $properties) {
                    $db->execute(
                        'INSERT INTO weave_node (id, tenant_id, kind, title, title_key, source, properties_json, created_at, updated_at) VALUES (:id, :t, :k, :title, :key, :s, :p, :c, :u)',
                        ['id' => $run . $id, 't' => 'default', 'k' => 'thing', 'title' => $run . $id, 'key' => $run . $id, 's' => 'test', 'p' => $properties, 'c' => $now, 'u' => $now],
                    );
                }
                foreach ([
                    ['flipped', 'me', 'guitar', 'part_of'],
                    ['said twice', 'me', 'olena', 'part_of'],
                    ['said already', 'olena', 'me', 'related_to'],
                    ['containment', 'folder', 'guitar', 'part_of'],
                ] as [$id, $from, $to, $relation]) {
                    $db->execute(
                        'INSERT INTO weave_edge (id, tenant_id, from_id, to_id, relation, weight, source, created_at, updated_at) VALUES (:id, :t, :f, :to, :r, 1, :s, :c, :u)',
                        ['id' => $run . $id, 't' => 'default', 'f' => $run . $from, 'to' => $run . $to, 'r' => $relation, 's' => 'test', 'c' => $now, 'u' => $now],
                    );
                }
                $patch = new RepairWeaveGrounding();
                $patch->apply(new DataPatchContext($db));
                $patch->apply(new DataPatchContext($db));
                foreach ($db->execute('SELECT id, from_id, to_id, relation FROM weave_edge WHERE id LIKE :run ORDER BY id', ['run' => $run . '%'])->fetchAll() as $row) {
                    $after[] = str_replace($run, '', implode(' | ', array_map(static fn (mixed $v): string => is_string($v) ? $v : '', $row)));
                }
                throw new RepairWeaveGroundingRollback();
            });
        } catch (RepairWeaveGroundingRollback) {
        } finally {
            $orm->shutdown();
        }

        self::assertSame([
            'containment | folder | guitar | part_of',
            'flipped | guitar | me | related_to',
            'said already | olena | me | related_to',
        ], $after);
    }
}

final class RepairWeaveGroundingRollback extends \RuntimeException
{
}
