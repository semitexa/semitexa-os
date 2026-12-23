<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Service;

use Semitexa\Core\Log\StaticLoggerBridge;
use Semitexa\Os\Attribute\AsOsTheme;
use Semitexa\Os\Domain\Contract\OsThemeInterface;
use Semitexa\Os\Domain\Model\Theme\OsTheme;

/**
 * The modules' themes (#[AsOsTheme]), discovered at worker boot and each
 * resolved per call. A class without the contract stops the boot; a theme that
 * fails while a page is drawn is logged and left out: the console opens anyway.
 */
final class OsThemes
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
            $attributes = class_exists($class) ? (new \ReflectionClass($class))->getAttributes(AsOsTheme::class) : [];
            if ($attributes === []) {
                continue;
            }
            if (!is_subclass_of($class, OsThemeInterface::class)) {
                throw new \LogicException(sprintf('#[AsOsTheme] class %s does not implement OsThemeInterface.', $class));
            }
            $found[] = [$attributes[0]->newInstance()->order, $class, static fn (): object => $resolve($class)];
        }
        usort($found, static fn (array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
        self::$factories = array_map(static fn (array $f): array => [$f[1], $f[2]], $found);
    }

    /** The theme of $site ('' for the default one), or null for the look of the OS. */
    public static function of(string $site): ?OsTheme
    {
        foreach (self::$factories as [$class, $resolve]) {
            try {
                $module = $resolve();
                $theme = $module instanceof OsThemeInterface ? $module->theme($site) : null;
            } catch (\Throwable $e) {
                StaticLoggerBridge::error('os', sprintf('OS theme %s failed: %s', $class, $e->getMessage()));
                continue;
            }
            if ($theme !== null) {
                return $theme;
            }
        }

        return null;
    }
}
