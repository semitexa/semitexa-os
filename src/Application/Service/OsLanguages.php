<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Service;

use Semitexa\Core\Request;
use Semitexa\Locale\Application\Service\Resolver\CookieLocaleResolver;
use Semitexa\Locale\Application\Service\Resolver\HeaderLocaleResolver;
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

    /** What the console's words fall back to where it has none in the language of the site. */
    private const string FALLBACK = 'en';

    private const array NAMES = ['uk' => 'українська', 'en' => 'English', 'de' => 'Deutsch', 'pl' => 'polski'];

    /** How people name a language in a phrase of the console's own languages. */
    private const array STEMS = ['uk' => ['укра', 'ukrain'], 'en' => ['англ', 'engl'], 'de' => ['нім', 'german'], 'pl' => ['поль', 'polsk', 'polish'], 'nn' => ['nynorsk']];

    /**
     * As the site writes them: a regional one ('en-gb') is spoken by its language's
     * pack, since the console looks its words up by the bare language.
     *
     * @return list<string>
     */
    public static function available(): array
    {
        $supported = LocaleContextStore::getSupportedLocales();
        if ($supported === []) {
            $supported = LocaleConfig::fromEnvironment()->supportedLocales;
        }
        $supported = array_values($supported);

        try {
            $catalog = Translator::getCatalog();
            $spoken = array_values(array_filter($supported, static fn (string $locale): bool => $catalog->has(self::PROBE, OsPreferences::canonicalLanguage($locale))));
            $loaded = array_filter($catalog->getLocales(), static fn (string $locale): bool => $catalog->has(self::PROBE, $locale)) !== [];
        } catch (\Throwable) {
            return $supported;
        }

        // No pack of the OS in any language is a process that never loaded them (a queue, a CLI tick).
        return $spoken === [] && !$loaded ? $supported : $spoken;
    }

    /** Whether the console has words of its own in this bare language: 'uk', not 'uk-ua'. */
    public static function hasWords(string $language): bool
    {
        try {
            return Translator::getCatalog()->has(self::PROBE, $language);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * The language of a person nobody knows yet, as a bare one: that of the address they opened, else
     * the one they chose here before (the `locale` cookie, where the site keeps one), else
     * another than the default that the site found for this request, else the first their browser asks
     * for that the console has, else the site's own.
     *
     * A site that carries its language in the address reads one without it as the default language,
     * whatever the browser asks for: one address, one language, for the pages it publishes. Whoever is
     * led to sign in has chosen no address, and read the default language there. The default one in the
     * address (`/en/os/login`) is seen here with LOCALE_REDIRECT_DEFAULT off only: with it on, such an
     * address is sent to the one without before any page is asked.
     */
    public static function ofVisitor(?Request $request): string
    {
        $ofRequest = OsPreferences::canonicalLanguage(LocaleContextStore::getLocale());
        if ($request === null) {
            return $ofRequest;
        }
        $available = self::available();
        if ($available === []) {
            return $ofRequest;
        }
        if (LocaleContextStore::isUrlPrefixEnabled() && self::inAddress($request->getServedPath(), $available)) {
            return $ofRequest;
        }
        $found = $ofRequest !== OsPreferences::canonicalLanguage(LocaleContextStore::getDefaultLocale()) && self::hasWords($ofRequest);
        $cookie = $request->getCookie(CookieLocaleResolver::DEFAULT_COOKIE_NAME);
        $preferred = ($cookie === '' ? null : self::listed($cookie))
            // The bare ones too: `en-US` and `en` are English where the site has `en-GB`.
            ?? ($found ? $ofRequest : new HeaderLocaleResolver([...$available, ...array_map(OsPreferences::canonicalLanguage(...), $available)])->resolve($request));

        return $preferred === null ? $ofRequest : OsPreferences::canonicalLanguage($preferred);
    }

    /**
     * Whether the address, as it was asked for, begins with one of them: `/en/os/login`.
     *
     * @param list<string> $languages
     */
    private static function inAddress(string $path, array $languages): bool
    {
        return in_array(explode('/', ltrim($path, '/'), 2)[0], $languages, true);
    }

    /** What the language calls itself. */
    public static function name(string $locale): string
    {
        $name = self::NAMES[$locale] ?? (class_exists(\Locale::class) ? \Locale::getDisplayLanguage($locale, $locale) : '');

        return is_string($name) && $name !== '' ? $name : $locale;
    }

    /** The available language of exactly this code, in any letter case, as the site writes it. */
    public static function listed(string $code): ?string
    {
        $plain = static fn (string $locale): string => strtolower(str_replace('_', '-', trim($locale)));
        foreach (self::available() as $locale) {
            if ($plain($locale) === $plain($code)) {
                return $locale;
            }
        }

        return null;
    }

    /**
     * The available language $said means, as the site writes it: a code in any letter case, a region
     * the site does not name apart ('uk-UA' where it has 'uk', 'en' where it has 'en-GB'), or a name,
     * its own or the English one, also where a word of a phrase begins with it; the longest that fits.
     * Null when it is none of them.
     */
    public static function match(string $said): ?string
    {
        $said = mb_strtolower(trim(str_replace('_', '-', $said)));
        if ($said === '') {
            return null;
        }
        $listed = self::listed($said);
        if ($listed !== null) {
            return $listed;
        }
        $meant = null;
        $longest = 2;
        foreach (self::available() as $locale) {
            $code = OsPreferences::canonicalLanguage($locale);
            $names = [self::name($code), ...self::STEMS[$code] ?? []];
            if (class_exists(\Locale::class)) {
                $names[] = (string) \Locale::getDisplayLanguage($code, 'en');
            }
            if (preg_match('/^[a-z]{2,3}(-[a-z0-9]+)*$/', $said) === 1 && OsPreferences::canonicalLanguage($said) === $code) {
                return $locale;
            }
            foreach ($names as $name) {
                if (mb_strlen($name) > $longest && preg_match('/(?<!\p{L})' . preg_quote(mb_strtolower($name), '/') . '/u', $said) === 1) {
                    $longest = mb_strlen($name);
                    $meant = $locale;
                }
            }
        }

        return $meant;
    }

    /** The available ones by their own names: "English, українська". */
    public static function names(): string
    {
        return implode(', ', array_map(self::name(...), self::available() ?: [self::FALLBACK]));
    }
}
