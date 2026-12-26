<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Service;

use Semitexa\Core\Attribute\WorkerState;
use Semitexa\Core\Environment;
use Semitexa\Core\Exception\NotFoundException;

/**
 * Whether the shell's assistant exists on this install.
 *
 * `SEMITEXA_OS_ASSISTANT` is `on` (the default, as before), `off`, or `auto`,
 * which is on only when a model provider is configured: a backend named, an
 * address or key set for one, or a connection of the platform's stored in the
 * window "AI providers". With it off the shell is a launcher of apps
 * driven by clicks alone: the intent, approve, suggestions, proactive and
 * conversation routes answer 404, and the planner warm-up and the weaver
 * timer never start, so nothing reaches for a model.
 *
 * Asked on each call, never kept: a connection that is added or taken away
 * counts in every worker without a restart.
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

    #[WorkerState('The store of the connections, which keeps what it reads for two seconds: made once in a worker, for the static question asked here.')]
    private static ?ModelConnections $connections = null;

    public static function isOn(): bool
    {
        return !self::isOff() && (self::mode() !== 'auto' || self::providerConfigured());
    }

    /** Off by the setting: nothing that is stored later brings it back, so nothing has to wait for it in the background. */
    public static function isOff(): bool
    {
        return in_array(self::mode(), ['off', '0', 'false', 'no'], true);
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

    private static function mode(): string
    {
        return strtolower(trim((string) Environment::getEnvValue(self::ENV, 'on')));
    }

    private static function providerConfigured(): bool
    {
        foreach (self::PROVIDER_SETTINGS as $name) {
            if (trim((string) Environment::getEnvValue($name, '')) !== '') {
                return true;
            }
        }

        try {
            return (self::$connections ??= new ModelConnections())->serving(ModelConnections::PLATFORM) !== [];
        } catch (\Throwable) {
            return false; // the database does not answer, and the desktop is there all the same
        }
    }
}
