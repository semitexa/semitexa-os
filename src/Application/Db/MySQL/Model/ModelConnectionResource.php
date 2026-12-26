<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Db\MySQL\Model;

use Semitexa\Orm\Adapter\MySqlType;
use Semitexa\Orm\Attribute\Column;
use Semitexa\Orm\Attribute\FromTable;
use Semitexa\Orm\Attribute\Index;
use Semitexa\Orm\Attribute\PrimaryKey;
use Semitexa\Orm\Attribute\Version;
use Semitexa\Orm\Metadata\HasColumnReferences;

/**
 * The connections to model providers. Not #[TenantScoped] on purpose: a site is served by its own rows or, when it
 * has none, by the platform's (tenant_id ''), so ModelConnections reads both by name; nothing else reads this table.
 * The key is there sealed alone (ModelKeys).
 */
#[FromTable(name: 'os_model_connection')]
#[Index(columns: ['tenant_id'], name: 'idx_os_model_connection_tenant')]
final readonly class ModelConnectionResource
{
    use HasColumnReferences;

    public function __construct(
        #[PrimaryKey(strategy: 'manual')]
        #[Column(type: MySqlType::Varchar, length: 36)]
        public string $id,

        #[Column(type: MySqlType::Varchar, length: 64)]
        public string $tenant_id,

        #[Column(type: MySqlType::Varchar, length: 60)]
        public string $name,

        #[Column(type: MySqlType::Varchar, length: 32)]
        public string $provider,

        #[Column(type: MySqlType::Varchar, length: 255)]
        public string $address,

        /** A JSON list, the main one first. */
        #[Column(type: MySqlType::Text)]
        public string $models,

        #[Column(type: MySqlType::Text)]
        public string $sealed_key,

        #[Column(type: MySqlType::Varchar, length: 16)]
        public string $sealed_with,

        #[Column(type: MySqlType::Datetime, nullable: true)]
        public ?\DateTimeImmutable $key_set_at,

        #[Column(type: MySqlType::Varchar, length: 64)]
        public string $key_set_by,

        #[Column(type: MySqlType::Bigint)]
        public int $chosen_at,

        #[Version]
        #[Column(type: MySqlType::Int)]
        public int $revision,

        /** A JSON object: the route a task asks by => the model it has of its own. */
        #[Column(type: MySqlType::Text, nullable: true)]
        public ?string $routes = null,
    ) {}
}
