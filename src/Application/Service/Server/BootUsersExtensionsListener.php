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
use Semitexa\Os\Application\Service\UsersExtensions;
use Semitexa\Os\Attribute\AsUsersExtension;

/** Registers the modules' #[AsUsersExtension] classes at worker boot. */
#[AsServerLifecycleListener(
    phase: ServerLifecyclePhase::WorkerStartAfterContainer->value,
    priority: -4,
    requiresContainer: true,
)]
final class BootUsersExtensionsListener implements ServerLifecycleListenerInterface
{
    #[InjectAsReadonly]
    protected ClassDiscovery $classDiscovery;

    #[InjectAsReadonly]
    protected ContainerInterface $container;

    public function handle(ServerLifecycleContext $context): void
    {
        UsersExtensions::discover(
            $this->classDiscovery->findClassesWithAttribute(AsUsersExtension::class),
            function (string $class): object {
                $extension = RequestScopedContainer::forCurrentExecution($this->container)->get($class);
                if (!is_object($extension)) {
                    throw new \LogicException(sprintf('%s did not resolve to an object.', $class));
                }

                return $extension;
            },
        );
    }
}
