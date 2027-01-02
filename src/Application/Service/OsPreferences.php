<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Service;

use Semitexa\Auth\Context\AuthContextStore;
use Semitexa\Core\Attribute\AsService;
use Semitexa\Core\Attribute\Config;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Request;
use Semitexa\Locale\Context\LocaleContextStore;
use Semitexa\Platform\Settings\Application\Service\SettingsStore;
use Semitexa\Platform\Settings\Domain\Contract\PersonalSettingClaimsInterface;
use Semitexa\Platform\Settings\Domain\Contract\SettingsStoreInterface;
use Semitexa\Platform\User\Auth\UserPrincipal;
use Semitexa\Platform\User\Domain\Model\PlatformUser;

/**
 * OS personalisation preferences — the assistant's name (defaults to Solomiia,
 * spelled in the console's own language) and the user's own name (empty =
 * unknown, the onboarding cue).
 *
 * Persisted in the database via the platform settings store (module `os`), not
 * a local file. Values are global (single-user OS); per-user scoping is a future
 * slice. Name-sanitisation policy (trim, cap length) lives here — the store just
 * persists the resulting strings.
 *
 * The settings store is injected for container-managed callers (handlers) and
 * lazily constructed for the skills that `new` this class outside DI
 * ({@see RenameAssistantSkill}, {@see SetUserNameSkill}).
 *
 * @phpstan-type Preferences array{assistant_name: string, user_name: string, theme_mode: string, timezone: string, locale: string, chill_apps: array<string, string>}
 */
#[AsService]
final class OsPreferences
{
    private const MODULE = 'os';
    private const KEY_ASSISTANT_NAME = 'assistant_name';
    private const KEY_USER_NAME = 'user_name';
    private const KEY_TIMEZONE = 'timezone';
    private const KEY_THEME_MODE = 'theme_mode';
    private const MAX_NAME_LEN = 24;
    /**
     * The assistant's name before anyone renames her, per console language.
     * The same person either way — Ukrainian writes her in Cyrillic, every
     * other language gets the transliteration the rest of the ecosystem uses.
     */
    private const DEFAULT_ASSISTANT_NAMES = ['uk' => 'Соломія'];
    private const DEFAULT_ASSISTANT_NAME = 'Solomiia';
    private const DEFAULT_TIMEZONE = 'Europe/Kyiv';

    /** Light/dark preference. 'auto' follows the OS (with a time-of-day fallback client-side). */
    private const THEME_MODES = ['auto', 'dark', 'light'];
    private const DEFAULT_THEME_MODE = 'auto';
    private const KEY_LOCALE = 'locale';

    /**
     * Remembered leisure-app choices for the Chill chips (activity => skill
     * name). First use routes through the planner; once an app opened, the
     * chip opens it directly — until the user asks to change it.
     */
    private const KEY_CHILL_APPS = 'chill_apps';

    /**
     * What each person sets for themselves (tk-os-console-private-per-user):
     * how they are called, their theme, language, time zone and leisure apps.
     * The assistant's name stays the site's.
     */
    private const PERSONAL = [self::KEY_USER_NAME, self::KEY_THEME_MODE, self::KEY_TIMEZONE, self::KEY_LOCALE, self::KEY_CHILL_APPS];
    private const CHILL_ACTIVITIES = ['music', 'video', 'game'];

    #[InjectAsReadonly]
    protected SettingsStoreInterface $settings;

    /**
     * The console's own language, when it differs from the site's.
     *
     * A public site's locale set is chosen for its visitors: an Italian theatre
     * offers it/en, and the request locale on any of its pages is one of those.
     * The people administering it are a different audience — often a different
     * language entirely — and without this the console would render in a locale
     * the OS has no catalog for, i.e. as raw message keys.
     */
    #[Config(env: 'SEMITEXA_OS_LOCALE', default: '')]
    protected string $localeOverride;

    /**
     * All preferences with defaults applied and values sanitised — safe to hand
     * straight to the shell.
     *
     * @return Preferences
     */
    public function all(): array
    {
        return [
            'assistant_name' => $this->cleanName($this->rawString(self::KEY_ASSISTANT_NAME)) ?? $this->defaultAssistantName(),
            'user_name' => $this->cleanName($this->rawString(self::KEY_USER_NAME)) ?? '',
            'theme_mode' => $this->themeMode(),
            'timezone' => $this->timezone()->getName(),
            'locale' => $this->locale(),
            'chill_apps' => $this->chillApps(),
        ];
    }

    /**
     * The remembered Chill leisure apps: activity => skill name (missing
     * activity = not chosen yet, the chip routes through the planner).
     *
     * @return array<string, string>
     */
    public function chillApps(): array
    {
        $raw = json_decode($this->rawString(self::KEY_CHILL_APPS), true);
        $apps = [];
        foreach (self::CHILL_ACTIVITIES as $activity) {
            $skill = is_array($raw) ? ($raw[$activity] ?? null) : null;
            if (is_string($skill) && $skill !== '') {
                $apps[$activity] = $skill;
            }
        }

        return $apps;
    }

    /**
     * Why these changes would be refused, before any is written, or null when every one is
     * valid: a request is applied whole or not at all (review, os#69: a valid theme was saved
     * and the response said ok while the time zone beside it was refused). An empty value is
     * one not asked for, as in the update. The setters check the same again.
     */
    public function refusalOf(string $assistantName = '', string $userName = '', string $themeMode = '', string $timezone = '', string $chillActivity = '', string $locale = ''): ?string
    {
        foreach ([$assistantName, $userName] as $name) {
            if (trim($name) !== '' && $this->cleanName($name) === null) {
                return $this->say('name', ['max' => self::MAX_NAME_LEN]);
            }
        }
        if (trim($themeMode) !== '' && !in_array(strtolower(trim($themeMode)), self::THEME_MODES, true)) {
            return $this->say('theme', ['modes' => implode(', ', self::THEME_MODES)]);
        }
        // An owner acting as the user leaves, and the user would go on in the owner's language and time zone.
        $person = AuthContextStore::getUser();
        $actedAs = $person instanceof UserPrincipal && $person->isActedAs();
        if (trim($timezone) !== '') {
            if ($actedAs) {
                return $this->say('timezone-is-theirs');
            }
            try {
                new \DateTimeZone(trim($timezone));
            } catch (\Exception) {
                return $this->say('timezone', ['zone' => trim($timezone)]);
            }
        }
        if (trim($chillActivity) !== '' && !in_array(strtolower(trim($chillActivity)), self::CHILL_ACTIVITIES, true)) {
            return $this->say('activity', ['activities' => implode(', ', self::CHILL_ACTIVITIES)]);
        }
        if (trim($locale) !== '') {
            if ($actedAs) {
                return $this->say('language-is-theirs');
            }
            if (OsLanguages::listed($locale) === null) {
                return $this->say('language', ['languages' => OsLanguages::names()]);
            }
        }

        return null;
    }

    /**
     * Why a value is refused, in the language of whoever asked for it.
     *
     * @param array<string, string|int> $params
     */
    private function say(string $why, array $params = []): string
    {
        return new OsWords($this->language())->say('os.preferences.refused.' . $why, $params);
    }

    /**
     * Remember (or, with an empty $skill, forget) the app behind a Chill chip.
     *
     * @throws \InvalidArgumentException on an unknown activity
     */
    public function setChillApp(string $activity, string $skill): void
    {
        $activity = strtolower(trim($activity));
        if (!in_array($activity, self::CHILL_ACTIVITIES, true)) {
            throw new \InvalidArgumentException($this->say('activity', ['activities' => implode(', ', self::CHILL_ACTIVITIES)]));
        }
        $apps = $this->chillApps();
        $skill = trim($skill);
        if ($skill === '') {
            unset($apps[$activity]);
        } else {
            $apps[$activity] = mb_substr($skill, 0, 80);
        }
        $this->write(self::KEY_CHILL_APPS, (string) json_encode($apps, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /**
     * The OS interface/assistant language, or '' = follow the request's own
     * locale resolution (path/header/cookie). Validated against the EFFECTIVE
     * (per-tenant) supported set when one is published for this request, else
     * the global pack — a stored locale the tenant no longer offers falls back
     * to '' rather than serving an unavailable language.
     */
    public function locale(): string
    {
        $raw = $this->rawString(self::KEY_LOCALE);
        if ($raw === '') {
            return '';
        }

        return OsLanguages::listed($raw) ?? '';
    }

    /** What this person chose, whoever asks; '' where they chose none, or one the site no longer offers. */
    public function chosenBy(string $userId): string
    {
        $chosen = $this->settings()->getForUser(self::MODULE, self::KEY_LOCALE, $userId);

        return is_string($chosen) && $chosen !== '' ? OsLanguages::listed($chosen) ?? '' : '';
    }

    /**
     * The language the console actually speaks: the stored preference, else the
     * SEMITEXA_OS_LOCALE override, else whatever locale the request resolved to.
     *
     * This is the single answer to "what language is this console in" — the
     * shell's string bundle and the assistant's default name both read it, so
     * they cannot disagree.
     */
    public function language(): string
    {
        $chosen = $this->locale();

        return $chosen === '' ? $this->defaultLanguage() : self::canonicalLanguage($chosen);
    }

    /** What it speaks where nobody chose, or the choice cannot be read. */
    public function defaultLanguage(): string
    {
        $override = $this->localeOverrideValue();

        return self::canonicalLanguage($override === '' ? LocaleContextStore::getLocale() : $override);
    }

    /** The same to a person nobody knows yet: SEMITEXA_OS_LOCALE, else {@see OsLanguages::ofVisitor()}. */
    public function visitorLanguage(?Request $request): string
    {
        $override = $this->localeOverrideValue();

        return $override === '' ? OsLanguages::ofVisitor($request) : self::canonicalLanguage($override);
    }

    /**
     * The bare language subtag: 'en-US', 'en_US' and 'EN' all answer 'en'.
     *
     * Only `locale()` reads a stored preference that was checked against the
     * supported list; the env override and the ambient locale arrive in
     * whatever shape they were written, and both callers of `language()` look
     * their answer up in a map keyed by the bare subtag — the reply-language
     * instruction and the shell's string catalog. An unnormalised 'en-US'
     * missed both silently. The shape is normalised, not the value: an override
     * naming a language the install does not ship is still honoured, because
     * pinning a console to one language is what the override is for.
     */
    public static function canonicalLanguage(string $locale): string
    {
        $locale = strtolower(trim($locale));
        if ($locale === '') {
            return '';
        }

        $separator = strcspn($locale, '-_');

        return substr($locale, 0, $separator);
    }

    /**
     * Set the OS language ('' clears back to request-driven resolution).
     *
     * @return Preferences the applied preferences
     *
     * @throws \InvalidArgumentException on a locale outside the supported set
     */
    public function setLocale(string $locale): array
    {
        $asked = trim($locale);
        $locale = $asked === '' ? '' : OsLanguages::listed($asked);
        if ($locale === null) {
            throw new \InvalidArgumentException(
                'Locale must be one of: ' . implode(', ', OsLanguages::available()) . ' (or empty to follow the request).',
            );
        }
        $this->write(self::KEY_LOCALE, $locale);

        return $this->all();
    }

    /** The light/dark preference — one of auto|dark|light (default auto). */
    public function themeMode(): string
    {
        $raw = $this->rawString(self::KEY_THEME_MODE);

        return in_array($raw, self::THEME_MODES, true) ? $raw : self::DEFAULT_THEME_MODE;
    }

    /**
     * Set the light/dark preference.
     *
     * @return Preferences the applied preferences
     *
     * @throws \InvalidArgumentException on an unknown mode
     */
    public function setThemeMode(string $mode): array
    {
        $mode = strtolower(trim($mode));
        if (!in_array($mode, self::THEME_MODES, true)) {
            throw new \InvalidArgumentException($this->say('theme', ['modes' => implode(', ', self::THEME_MODES)]));
        }
        $this->write(self::KEY_THEME_MODE, $mode);

        return $this->all();
    }

    /**
     * Her name in the console's language, used until someone renames her.
     * An unlisted language gets the Latin spelling rather than a guess.
     */
    private function defaultAssistantName(): string
    {
        $language = strtolower(substr($this->language(), 0, 2));

        return self::DEFAULT_ASSISTANT_NAMES[$language] ?? self::DEFAULT_ASSISTANT_NAME;
    }

    /**
     * #[Config] only fills the property for container-managed instances; the
     * skills that `new` this class read the same variable directly.
     */
    private function localeOverrideValue(): string
    {
        return trim(isset($this->localeOverride) && $this->localeOverride !== ''
            ? $this->localeOverride
            : (string) getenv('SEMITEXA_OS_LOCALE'));
    }

    public function assistantName(): string
    {
        return $this->all()['assistant_name'];
    }

    /** The user's name, or '' when the OS does not know it yet. */
    public function userName(): string
    {
        return $this->all()['user_name'];
    }

    /**
     * The OS wall-clock timezone. The server runs in UTC, but the single user's
     * intent ("meet at 13:00") is in their local time, so time-aware skills parse
     * and display against this. Defaults to {@see self::DEFAULT_TIMEZONE}; an
     * invalid stored value falls back rather than throwing.
     */
    public function timezone(): \DateTimeZone
    {
        $raw = $this->rawString(self::KEY_TIMEZONE);

        try {
            return new \DateTimeZone($raw !== '' ? $raw : self::DEFAULT_TIMEZONE);
        } catch (\Exception) {
            return new \DateTimeZone(self::DEFAULT_TIMEZONE);
        }
    }

    /**
     * Set the OS wall-clock timezone (an IANA identifier, e.g. "Europe/Kyiv").
     * The shell auto-detects the browser's zone on boot and reconciles it here.
     *
     * @return Preferences the applied preferences
     *
     * @throws \InvalidArgumentException on an unknown identifier
     */
    public function setTimezone(string $timezone): array
    {
        $timezone = trim($timezone);

        try {
            $zone = new \DateTimeZone($timezone);
        } catch (\Exception) {
            throw new \InvalidArgumentException($this->say('timezone', ['zone' => $timezone]));
        }
        $this->write(self::KEY_TIMEZONE, $zone->getName());

        return $this->all();
    }

    /**
     * Rename the assistant. Returns the applied preferences (name as stored,
     * after sanitising).
     *
     * @return Preferences
     *
     * @throws \InvalidArgumentException when the name is empty after cleaning
     */
    public function setAssistantName(string $name): array
    {
        $this->store(self::KEY_ASSISTANT_NAME, $name);

        return $this->all();
    }

    /**
     * Set the user's name.
     *
     * @return Preferences the applied preferences
     *
     * @throws \InvalidArgumentException when the name is empty after cleaning
     */
    public function setUserName(string $name): array
    {
        $this->store(self::KEY_USER_NAME, $name);

        return $this->all();
    }

    /**
     * Until they say otherwise, call them by the account's name and speak the language of the page they signed in on,
     * $language: that page may have it from its address, and no window of the console has one there. Whose it is has to
     * be named: while one signs in the request is nobody's, and what is kept then would be the site's.
     *
     * @param PersonalSettingClaimsInterface|null $claims none: no language is kept
     */
    public function introduce(PlatformUser $user, string $language = '', ?PersonalSettingClaimsInterface $claims = null): void
    {
        $account = $user->getId();
        $settings = $this->settings();
        // getDisplayName() falls back to the email; an identity with neither is given no name.
        $name = $this->cleanName($user->getDisplayName());
        if ($name !== null && $settings->getForUser(self::MODULE, self::KEY_USER_NAME, $account) === null) {
            $settings->setForUser(self::MODULE, self::KEY_USER_NAME, $name, $account);
        }
        $offered = $claims === null || $language === '' || $this->localeOverrideValue() !== '' ? null : OsLanguages::match($language);
        // The language the site was given before each person had their own stays its owner's and admins' (OsPersonalSetting).
        if ($offered !== null && !($user->getRole()->canManageUsers() && $settings->get(self::MODULE, self::KEY_LOCALE) !== null)) {
            // Only where there still is none: one they pick in another window at this very moment stays.
            $claims?->claimForUser(self::MODULE, self::KEY_LOCALE, null, $offered, $account);
        }
    }

    /** {@see userName()} of an account nobody is signed in to now: for the weaver. */
    public function userNameOf(string $account): string
    {
        $name = $this->settings()->getForUser(self::MODULE, self::KEY_USER_NAME, $account);

        return is_string($name) ? $name : '';
    }

    private function store(string $key, string $name): void
    {
        $clean = $this->cleanName($name);
        if ($clean === null) {
            throw new \InvalidArgumentException($this->say('name', ['max' => self::MAX_NAME_LEN]));
        }

        $this->write($key, $clean);
    }

    private function rawString(string $key): string
    {
        // The name kept for the site before each person had their own is one person's: nobody else is called by it.
        $value = in_array($key, self::PERSONAL, true)
            ? OsPersonalSetting::read($this->settings(), self::MODULE, $key, sharedDefault: $key !== self::KEY_USER_NAME)
            : $this->settings()->get(self::MODULE, $key);

        return is_string($value) ? $value : '';
    }

    private function write(string $key, string $value): void
    {
        if (in_array($key, self::PERSONAL, true)) {
            OsPersonalSetting::write($this->settings(), self::MODULE, $key, $value);

            return;
        }
        $this->settings()->set(self::MODULE, $key, $value);
    }

    /**
     * Normalise a proposed name: strip control chars, collapse whitespace, trim,
     * cap length. Returns null when nothing usable remains.
     */
    private function cleanName(string $name): ?string
    {
        $name = (string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $name);
        $name = trim((string) preg_replace('/\s+/', ' ', $name));
        if ($name === '') {
            return null;
        }
        if (mb_strlen($name) > self::MAX_NAME_LEN) {
            $name = mb_substr($name, 0, self::MAX_NAME_LEN);
        }

        return $name;
    }

    private function settings(): SettingsStoreInterface
    {
        return $this->settings ??= new SettingsStore();
    }
}
