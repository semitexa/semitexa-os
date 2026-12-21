<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Service;

use Semitexa\Core\Log\StaticLoggerBridge;
use Semitexa\Os\Attribute\AsUsersExtension;
use Semitexa\Os\Domain\Contract\Users\UserCardActionInterface;
use Semitexa\Os\Domain\Contract\Users\UserCardSectionInterface;
use Semitexa\Os\Domain\Contract\Users\UsersColumnInterface;

/**
 * The modules' additions to the Users app (#[AsUsersExtension]), discovered at
 * worker boot and each resolved per call, so its injections are the visitor's.
 * A class that implements none of the three contracts stops the boot.
 */
final class UsersExtensions
{
    /** @var list<\Closure(): object> in order */
    private static array $factories = [];

    /**
     * @param iterable<string>         $classes
     * @param callable(string): object $resolve
     */
    public static function discover(iterable $classes, callable $resolve): void
    {
        $found = [];
        foreach ($classes as $class) {
            if (!class_exists($class)) {
                continue;
            }
            $attributes = (new \ReflectionClass($class))->getAttributes(AsUsersExtension::class);
            if ($attributes === []) {
                continue;
            }
            if (!is_subclass_of($class, UsersColumnInterface::class) && !is_subclass_of($class, UserCardSectionInterface::class) && !is_subclass_of($class, UserCardActionInterface::class)) {
                throw new \LogicException(sprintf('#[AsUsersExtension] class %s implements none of UsersColumnInterface, UserCardSectionInterface, UserCardActionInterface.', $class));
            }
            $found[] = [$attributes[0]->newInstance()->order, $class, static fn (): object => $resolve($class)];
        }
        usort($found, static fn (array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
        self::$factories = array_map(static fn (array $f): \Closure => $f[2], $found);
    }

    /** Test seam. */
    public static function add(object $extension): void
    {
        self::$factories[] = static fn (): object => $extension;
    }

    public static function reset(): void
    {
        self::$factories = [];
    }

    /** @return list<UsersColumnInterface> */
    public static function columns(): array
    {
        return self::of(UsersColumnInterface::class);
    }

    /** @return list<UserCardSectionInterface> */
    public static function sections(): array
    {
        return self::of(UserCardSectionInterface::class);
    }

    /** @return list<UserCardActionInterface> */
    public static function actions(): array
    {
        return self::of(UserCardActionInterface::class);
    }

    public static function action(string $name): ?UserCardActionInterface
    {
        foreach (self::actions() as $action) {
            if ($action->name() === $name) {
                return $action;
            }
        }

        return null;
    }

    /** Says in the log what failed, without the visitor seeing more than "unavailable". */
    public static function failed(object $extension, \Throwable $e): void
    {
        StaticLoggerBridge::error('os', sprintf('Users extension %s failed: %s', $extension::class, $e->getMessage()));
    }

    /**
     * @template T of object
     * @param class-string<T> $contract
     * @return list<T>
     */
    private static function of(string $contract): array
    {
        $out = [];
        foreach (self::$factories as $factory) {
            $extension = $factory();
            if ($extension instanceof $contract) {
                $out[] = $extension;
            }
        }

        return $out;
    }
}
