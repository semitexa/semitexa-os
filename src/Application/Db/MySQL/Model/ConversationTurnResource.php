<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Db\MySQL\Model;

use Semitexa\Orm\Adapter\MySqlType;
use Semitexa\Orm\Attribute\Column;
use Semitexa\Orm\Attribute\FromTable;
use Semitexa\Orm\Attribute\Index;
use Semitexa\Orm\Attribute\OwnerScoped;
use Semitexa\Orm\Attribute\PrimaryKey;
use Semitexa\Orm\Attribute\TenantScoped;
use Semitexa\Orm\Metadata\HasColumnReferences;
use Semitexa\Orm\Metadata\HasRelationReferences;

/**
 * ORM resource for one turn of the OS dialog transcript.
 *
 * The primary key is a UUIDv7 supplied by the store: v7's 48-bit millisecond
 * timestamp prefix means lexicographic id order IS chronological order, so the
 * transcript reads back in sequence without a separate ordering column.
 *
 * Tenant-scoped (`same_storage` column strategy, mirroring
 * `CalendarEventResource`): every read runs under the ambient tenant and every
 * write is stamped with it, so one tenant's OS can never read or clear
 * another's transcript. Rows carry the literal `'default'` sentinel for the
 * default/single-tenant context.
 *
 * Owner-scoped too (tk-os-console-private-per-user): each account reads and
 * writes only its own conversation; the owner is stamped from the signed-in
 * account, or named by the store (a desktop whose sign-in is off, the weaver).
 * A turn kept from before turns had an owner has none until the store gives
 * it one (see ConversationStore::claimShared()).
 *
 * `final readonly` + constructor-promoted columns per the current ORM contract.
 */
#[FromTable(name: 'os_conversation_turn')]
#[Index(columns: ['tenant_id', 'id'], name: 'idx_os_conversation_scope_id')]
#[Index(columns: ['tenant_id', 'owner_id', 'id'], name: 'idx_os_conversation_owner_id')]
#[TenantScoped(strategy: 'same_storage', column: 'tenant_id')]
#[OwnerScoped(column: 'owner_id')]
final readonly class ConversationTurnResource
{
    use HasColumnReferences;
    use HasRelationReferences;

    public function __construct(
        #[PrimaryKey(strategy: 'manual')]
        #[Column(type: MySqlType::Varchar, length: 36)]
        public string $id,

        /** Owning tenant; the ORM tenant gate filters every query by this. */
        #[Column(type: MySqlType::Varchar, length: 64, nullable: true)]
        public ?string $tenant_id,

        #[Column(type: MySqlType::Varchar, length: 16)]
        public string $role,

        #[Column(type: MySqlType::LongText)]
        public string $text,

        /** JSON-encoded per-turn metadata (decision, skill, surface). */
        #[Column(type: MySqlType::LongText)]
        public string $meta_json,

        #[Column(type: MySqlType::Datetime)]
        public \DateTimeImmutable $created_at,
        /** The account whose conversation this is; null on a turn from before turns had one. */
        #[Column(type: MySqlType::Varchar, length: 64, nullable: true)]
        public ?string $owner_id = null,
    ) {}
}
