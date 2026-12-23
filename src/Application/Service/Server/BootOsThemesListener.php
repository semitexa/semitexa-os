<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Service\Server;

use Psr\Container\ContainerInterface;
use Semitexa\Core\Attribute\AsServerLifecycleListener;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Container\RequestScopedContainer;
use Semitexa\Core\Discovery\ClassDiscovery;
use Semitexa\Core\Server\Lifecycle\ServerLifecycleContext;
use Semitexa\Core\Server\Lifecycle\ServerLifecycleListenerInterface;
use Semitexa\Core\Server\Lifecycle\ServerLifecyclePhase;
use Semitexa\Os\Application\Service\OsThemes;
use Semitexa\Os\Attribute\AsOsTheme;

/** Registers the modules' #[AsOsTheme] classes at worker boot. */
#[AsServerLifecycleListener(
    phase: ServerLifecyclePhase::WorkerStartAfterContainer->value,
    priority: -4,
    requiresContainer: true,
)]
final class BootOsThemesListener implements ServerLifecycleListenerInterface
{
    #[InjectAsReadonly]
    protected ClassDiscovery $classDiscovery;

    #[InjectAsReadonly]
    protected ContainerInterface $container;

    public function handle(ServerLifecycleContext $context): void
    {
        OsThemes::discover(
            $this->classDiscovery->findClassesWithAttribute(AsOsTheme::class),
            function (string $class): object {
                $theme = RequestScopedContainer::forCurrentExecution($this->container)->get($class);
                if (!is_object($theme)) {
                    throw new \LogicException(sprintf('%s did not resolve to an object.', $class));
                }

                return $theme;
            },
        );
    }
}
