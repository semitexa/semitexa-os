<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Db\MySQL\Mapper;

use Semitexa\Orm\Attribute\AsMapper;
use Semitexa\Orm\Domain\Contract\ResourceModelMapperInterface;
use Semitexa\Os\Application\Db\MySQL\Model\ModelConnectionResource;
use Semitexa\Os\Domain\Model\ModelConnection;

#[AsMapper(resourceModel: ModelConnectionResource::class, domainModel: ModelConnection::class)]
final class ModelConnectionMapper implements ResourceModelMapperInterface
{
    public function toDomain(object $resourceModel): object
    {
        $resourceModel instanceof ModelConnectionResource
            || throw new \InvalidArgumentException('Unexpected resource model.');

        $models = json_decode($resourceModel->models, true);
        $models = array_values(array_filter(is_array($models) ? $models : [], static fn (mixed $model): bool => is_string($model) && $model !== ''));
        $routes = [];
        foreach ((array) json_decode($resourceModel->routes ?? '', true) as $route => $model) {
            if (is_string($route) && is_string($model)) {
                $routes[$route] = $model;
            }
        }

        return new ModelConnection(
            id: $resourceModel->id,
            site: $resourceModel->tenant_id,
            name: $resourceModel->name,
            provider: $resourceModel->provider,
            address: $resourceModel->address,
            // No model the provider could have: it refuses, instead of another connection answering for this one.
            models: $models === [] ? ['?'] : $models,
            sealedKey: $resourceModel->sealed_key,
            sealedWith: $resourceModel->sealed_with,
            keySetAt: $resourceModel->key_set_at,
            keySetBy: $resourceModel->key_set_by,
            chosenAt: $resourceModel->chosen_at,
            revision: $resourceModel->revision,
            routes: $routes,
        );
    }

    public function toSourceModel(object $domainModel): object
    {
        $domainModel instanceof ModelConnection
            || throw new \InvalidArgumentException('Unexpected domain model.');

        return new ModelConnectionResource(
            id: $domainModel->getId(),
            tenant_id: $domainModel->getSite(),
            name: $domainModel->getName(),
            provider: $domainModel->getProvider(),
            address: $domainModel->getAddress(),
            models: json_encode($domainModel->getModels(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            sealed_key: $domainModel->getSealedKey(),
            sealed_with: $domainModel->getSealedWith(),
            key_set_at: $domainModel->getKeySetAt(),
            key_set_by: $domainModel->getKeySetBy(),
            chosen_at: $domainModel->getChosenAt(),
            revision: $domainModel->getRevision(),
            routes: $domainModel->getRoutes() === [] ? null : json_encode($domainModel->getRoutes(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        );
    }
}
