<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Service;

use Semitexa\Core\Attribute\AsService;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Environment;
use Semitexa\Llm\Application\Service\LlmProviderRegistry;
use Semitexa\Llm\Application\Service\LlmProviderResolver;
use Semitexa\Llm\Application\Service\LlmRoutes;
use Semitexa\Llm\Domain\Contract\LlmRouteOverrideInterface;
use Semitexa\Llm\Domain\Enum\LlmBackend;
use Semitexa\Llm\Domain\Enum\LlmStanding;
use Semitexa\Llm\Domain\Model\LlmProviderType;
use Semitexa\Os\Domain\Model\ModelConnection;
use Semitexa\Platform\User\Domain\Contract\PlatformUserRepositoryInterface;

/**
 * What the AI providers window is told of the connections. Of a key only that there is one, since when and from whom.
 *
 * @phpstan-type OfSettings array{name: string, title: string, address: string, models: list<string>, inUse: bool, said: string, replace: string}
 * @phpstan-type Shown array{id: string, revision: int, name: string, provider: string, title: string, address: string, models: non-empty-list<string>, routes: array<string, string>, inUse: bool, hasKey: bool, key: string, broken: bool}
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
    protected LlmRoutes $routes;

    #[InjectAsReadonly]
    protected LlmProviderRegistry $kinds;

    #[InjectAsReadonly(optional: true)]
    protected LlmRouteOverrideInterface $routeOverride;

    #[InjectAsReadonly]
    protected PlatformUserRepositoryInterface $users;

    /** @return list<LlmProviderType> what a connection can be made to */
    public function types(): array
    {
        return $this->providers->types();
    }

    /**
     * The tasks that can have a model of their own, in the language of the console: a package says its own in English,
     * and the packs here may have it under a key made of the route's name, as they have the titles of skills.
     * `setting` is named where .env has a model for the task: that one serves it while none is chosen here. `decided`:
     * the project names the models of the task itself, and what is chosen here is not used while it does.
     *
     * @return list<array{route: string, title: string, setting: string, decided: bool}> by the alphabet
     */
    public function tasks(OsWords $words): array
    {
        $titles = [];
        foreach ($this->routes->titles() as $route => $title) {
            $titles[$route] = $words->say('os.providers.task.' . $route, [], $title);
        }
        $tasks = [];
        foreach (OsWords::sorted($titles) as $route => $title) {
            $setting = LlmRoutes::settingOf($route);
            $tasks[] = ['route' => $route, 'title' => $title, 'setting' => trim((string) Environment::getEnvValue($setting, '')) === '' ? '' : $setting, 'decided' => $this->isDecided($route)];
        }

        return $tasks;
    }

    /** As the resolver has it: by a bound override that names a provider there is. */
    private function isDecided(string $route): bool
    {
        try {
            $members = isset($this->routeOverride) ? $this->routeOverride->members($route) ?? [] : [];

            return array_any($members, fn (string $member): bool => $this->kinds->isDeclared(strtolower(trim(explode(':', $member, 2)[0]))));
        } catch (\Throwable) {
            return false; // the resolver goes on without it as well, and says why in the log
        }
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
                'routes' => array_intersect($connection->getRoutes(), $connection->getModels()),
                'inUse' => $i === 0,
                'hasKey' => $connection->hasKey(),
                'key' => $opens ? self::keySaid($connection, $names[$connection->getKeySetBy()], $words) : $words->say('os.providers.refused.key-does-not-open'),
                'broken' => !$opens,
            ];
        }

        return $shown;
    }

    /**
     * The providers of the server's settings (.env). With none of them told of, an empty list would say that nothing is
     * connected while the assistant answers by a key of the settings (tk-llm-env-connection-is-not-in-the-window).
     * `replace`: the kind of connection that can take its place, '' when there is none or one has taken it already.
     *
     * @return list<OfSettings> those in use first
     */
    public function ofSettings(OsWords $words): array
    {
        $kinds = array_column($this->types(), 'name');
        $shown = [];
        foreach ($this->providers->ofSettings(array_keys($this->routes->titles())) as $one) {
            // The Ollama beside the application is connected as any other server of it is: by its address.
            $kind = $one->name === LlmBackend::Local->value ? LlmBackend::RemoteOllama->value : $one->name;
            $isReplaced = $one->standing === LlmStanding::Unused && $one->missing === [];
            $said = match (true) {
                $one->missing === [] => $one->standing->value,
                $one->standing === LlmStanding::Unused => 'missing',
                default => 'partly',
            };
            $shown[] = [
                'name' => $one->name,
                'title' => $one->title,
                'address' => $one->address,
                'models' => $one->models,
                'inUse' => $one->standing === LlmStanding::InUse,
                'said' => $words->say('os.providers.settings.' . $said, ['names' => implode(', ', $one->missing)]),
                'replace' => !$isReplaced && in_array($kind, $kinds, true) ? $kind : '',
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
