<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Service;

use Semitexa\Core\Log\StaticLoggerBridge;
use Semitexa\Os\Attribute\AsUsersExtension;
use Semitexa\Os\Domain\Contract\Users\UserCardActionInterface;
use Semitexa\Os\Domain\Contract\Users\UserCardSectionInterface;
use Semitexa\Os\Domain\Contract\Users\UsersColumnInterface;
use Semitexa\PlatformUi\Domain\Model\Field\UiField;

/**
 * The modules' additions to the Users app (#[AsUsersExtension]), discovered at
 * worker boot and each resolved per call, so its injections are the visitor's.
 * A class that implements none of the three contracts stops the boot.
 */
final class UsersExtensions
{
    /** @var list<array{string, \Closure(): object}> each class and its resolver, in order */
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
        self::$factories = array_map(static fn (array $f): array => [$f[1], $f[2]], $found);
    }

    /** Test seam. */
    public static function add(object $extension): void
    {
        self::$factories[] = [$extension::class, static fn (): object => $extension];
    }

    public static function reset(): void
    {
        self::$factories = [];
    }

    /**
     * Each module column with its field. One whose field cannot be read is left out, so the
     * accounts themselves are still listed.
     *
     * @return list<array{UsersColumnInterface, UiField}>
     */
    public static function columns(): array
    {
        $out = [];
        foreach (self::of(UsersColumnInterface::class) as $column) {
            try {
                $out[] = [$column, $column->column()];
            } catch (\Throwable $e) {
                self::failed($column, $e);
            }
        }

        return $out;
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
            try {
                if ($action->name() === $name) {
                    return $action;
                }
            } catch (\Throwable $e) {
                self::failed($action, $e);
            }
        }

        return null;
    }

    /** Says in the log what failed, without the visitor seeing more than "unavailable". */
    public static function failed(object|string $extension, \Throwable $e): void
    {
        StaticLoggerBridge::error('os', sprintf('Users extension %s failed: %s', is_object($extension) ? $extension::class : $extension, $e->getMessage()));
    }

    /**
     * One that cannot be built is logged and left out: the others and the page itself go on.
     *
     * @template T of object
     * @param class-string<T> $contract
     * @return list<T>
     */
    private static function of(string $contract): array
    {
        $out = [];
        foreach (self::$factories as [$class, $resolve]) {
            if (!is_a($class, $contract, true)) {
                continue;
            }
            try {
                $extension = $resolve();
            } catch (\Throwable $e) {
                self::failed($class, $e);
                continue;
            }
            if ($extension instanceof $contract) {
                $out[] = $extension;
            }
        }

        return $out;
    }
}
