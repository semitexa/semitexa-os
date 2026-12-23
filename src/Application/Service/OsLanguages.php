<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Service;

use Semitexa\Locale\Configuration\LocaleConfig;
use Semitexa\Locale\Context\LocaleContextStore;
use Semitexa\Ssr\Application\Service\I18n\Translator;

/**
 * The languages the console can really speak on this site: those the site supports that have the
 * OS's own words. The one list behind the stored preference, the set-locale skill and its answers;
 * the assistant used to offer Polish and German to a site that has neither. A project adds a
 * language with its own `os.*` pack. Read per request, since the supported set is the tenant's.
 */
final class OsLanguages
{
    /** A key every OS pack has: a language without it has no pack. */
    private const string PROBE = 'os.replies.locale.ask';

    private const array NAMES = ['uk' => 'українська', 'en' => 'English', 'de' => 'Deutsch', 'pl' => 'polski'];

    /** @return list<string> */
    public static function available(): array
    {
        $supported = LocaleContextStore::getSupportedLocales();
        if ($supported === []) {
            $supported = LocaleConfig::fromEnvironment()->supportedLocales;
        }
        $supported = array_values($supported);

        try {
            $catalog = Translator::getCatalog();
            $spoken = array_values(array_filter($supported, static fn (string $locale): bool => $catalog->has(self::PROBE, $locale)));
        } catch (\Throwable) {
            return $supported;
        }

        // No pack at all is a process that never loaded them (a queue, a CLI tick), not a mute console.
        return $spoken === [] ? $supported : $spoken;
    }

    /** What the language calls itself. */
    public static function name(string $locale): string
    {
        $name = self::NAMES[$locale] ?? (class_exists(\Locale::class) ? \Locale::getDisplayLanguage($locale, $locale) : '');

        return is_string($name) && $name !== '' ? $name : $locale;
    }

    /** The available ones by their own names: "English, українська". */
    public static function names(): string
    {
        return implode(', ', array_map(self::name(...), self::available()));
    }
}
