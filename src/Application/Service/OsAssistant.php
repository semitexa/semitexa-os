<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Service;

use Semitexa\Core\Environment;
use Semitexa\Core\Exception\NotFoundException;

/**
 * Whether the shell's assistant exists on this install.
 *
 * `SEMITEXA_OS_ASSISTANT` is `on` (the default, as before), `off`, or `auto`,
 * which is on only when a model provider is configured: a backend named, or
 * an address or key set for one. With it off the shell is a launcher of apps
 * driven by clicks alone: the intent, approve, suggestions, proactive and
 * conversation routes answer 404, and the planner warm-up and the weaver
 * timer never start, so nothing reaches for a model.
 *
 * Read from the environment on each call, never cached: a worker restart is
 * not needed to read a changed setting in tests, and the read is a lookup.
 */
final class OsAssistant
{
    public const ENV = 'SEMITEXA_OS_ASSISTANT';

    /** A provider counts as configured when one of these is set. */
    private const PROVIDER_SETTINGS = [
        'LLM_BACKEND',
        'LLM_BASE_URL',
        'LLM_REMOTE_OLLAMA_URL',
        'GEMINI_API_KEY',
        'ANTHROPIC_API_KEY',
    ];

    public static function isOn(): bool
    {
        $mode = strtolower(trim((string) Environment::getEnvValue(self::ENV, 'on')));

        return match ($mode) {
            'off', '0', 'false', 'no' => false,
            'auto' => self::providerConfigured(),
            default => true,
        };
    }

    /**
     * For a handler of an assistant route: with the assistant off the route
     * does not exist.
     *
     * @throws NotFoundException
     */
    public static function refuseWhenOff(string $route): void
    {
        if (!self::isOn()) {
            throw new NotFoundException('Route', $route);
        }
    }

    private static function providerConfigured(): bool
    {
        foreach (self::PROVIDER_SETTINGS as $name) {
            if (trim((string) Environment::getEnvValue($name, '')) !== '') {
                return true;
            }
        }

        return false;
    }
}
