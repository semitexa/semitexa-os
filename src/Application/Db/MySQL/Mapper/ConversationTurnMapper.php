<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Db\MySQL\Mapper;

use Semitexa\Orm\Attribute\AsMapper;
use Semitexa\Orm\Domain\Contract\ResourceModelMapperInterface;
use Semitexa\Os\Application\Db\MySQL\Model\ConversationTurnResource;
use Semitexa\Os\Domain\Model\ConversationTurn;

/**
 * The bridge between the MySQL row and one turn of the conversation. The meta
 * is a JSON string in the column and an array in the turn — the encoding is the
 * table's, decoded once here rather than at every read site.
 */
#[AsMapper(resourceModel: ConversationTurnResource::class, domainModel: ConversationTurn::class)]
final class ConversationTurnMapper implements ResourceModelMapperInterface
{
    public function toDomain(object $resourceModel): object
    {
        $resourceModel instanceof ConversationTurnResource
            || throw new \InvalidArgumentException('Unexpected resource model.');

        $decoded = json_decode($resourceModel->meta_json, true);
        /** @var array<string, mixed> $meta */
        $meta = is_array($decoded) ? $decoded : [];

        return new ConversationTurn(
            id: $resourceModel->id,
            tenantId: $resourceModel->tenant_id,
            role: $resourceModel->role,
            text: $resourceModel->text,
            // A malformed row must not break a transcript read.
            meta: $meta,
            createdAt: $resourceModel->created_at,
            ownerId: $resourceModel->owner_id,
        );
    }

    public function toSourceModel(object $domainModel): object
    {
        $domainModel instanceof ConversationTurn || throw new \InvalidArgumentException('Unexpected domain model.');

        return new ConversationTurnResource(
            id: $domainModel->getId(),
            tenant_id: $domainModel->getTenantId(),
            role: $domainModel->getRole(),
            text: $domainModel->getText(),
            meta_json: self::encode($domainModel->getMeta()),
            created_at: $domainModel->getCreatedAt() ?? new \DateTimeImmutable(),
            owner_id: $domainModel->getOwnerId(),
        );
    }

    /** @param array<string, mixed> $meta */
    public static function encode(array $meta): string
    {
        return json_encode($meta, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
