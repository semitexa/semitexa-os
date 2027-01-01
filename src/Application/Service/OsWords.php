<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Service;

use Semitexa\Core\Attribute\WorkerState;
use Semitexa\Core\Lifecycle\CurrentRequestStore;
use Semitexa\Locale\Context\LocaleContextStore;
use Semitexa\Platform\User\Domain\Enum\AccountRefusal;
use Semitexa\Ssr\Application\Service\I18n\Translator;

/**
 * What the console says, in its own language: on a page written in PHP, in what that page's script
 * shows, in an endpoint's answer. Made once for a page or an answer: the language is read then, not
 * again for each of a page's dozens of texts.
 *
 * A key is the whole one (`os.settings.title`). Its text is the language's, then that of the site's own
 * fallback (LOCALE_FALLBACK), then the English one, and where no catalog was loaded (a command, a test)
 * the English this package ships, read from its own en.json: the one place for a page's English, the
 * code names keys only. A bare key is said only where nobody has a text for it.
 */
final class OsWords
{
    private const string ENGLISH = 'en';

    /** What the catalog puts before a key of this package's files. */
    private const string MODULE = 'os.';

    /** @var array<string, string>|null */
    #[WorkerState('The English texts this package ships, by key: read once per worker from its own file; holds no request data.')]
    private static ?array $shipped = null;

    /** @var array<string, \IntlDateFormatter> by the pattern each writes */
    private array $dates = [];

    /** @param string $language a bare one ('uk'); {@see ofConsole()} for the person's own, {@see ofVisitor()} before there is one */
    public function __construct(private readonly string $language = self::ENGLISH) {}

    /** In the language this person's console speaks. */
    public static function ofConsole(): self
    {
        $preferences = new OsPreferences();
        try {
            return new self($preferences->language());
        } catch (\Throwable) {
            return new self($preferences->defaultLanguage()); // the settings cannot be read: what was refused is refused all the same
        }
    }

    /**
     * To whoever has not said who they are: in the language of the address, or else of their browser
     * ({@see OsLanguages::ofVisitor()}). Nobody's settings are read: the one the site still keeps from
     * before each person had their own is its owner's.
     */
    public static function ofVisitor(): self
    {
        return new self(new OsPreferences()->visitorLanguage(CurrentRequestStore::get()));
    }

    /**
     * Plain text: whoever puts it into markup escapes it.
     *
     * @param array<string, string|int|float> $params by the bare name: ['days' => 7] for "{{days}} days"
     * @param string|null $english where no pack has the key: another module's text, a kind added later
     */
    public function say(string $key, array $params = [], ?string $english = null): string
    {
        return self::filled($this->text($key, $english), $params);
    }

    /**
     * The same for markup. The text is escaped as its values are: a site's own wording of it is what
     * somebody typed. Only $markup (a `<code>` in the middle of a sentence) goes in as it is.
     *
     * @param array<string, string|int|float> $params
     * @param array<string, string> $markup
     */
    public function html(string $key, array $params = [], array $markup = []): string
    {
        return self::filled(self::escaped($this->text($key)), array_map(self::escaped(...), $params) + $markup);
    }

    /**
     * Markup the code wrote, with every `{{key}}` in it said, escaped (the keys are what follows $under),
     * and every one of $parts put in. In one pass: neither a site's own wording nor what somebody typed
     * is looked through for places to fill.
     *
     * @param array<string, string> $parts markup by the mark of its place: ['%ROWS%' => '<li>…</li>']
     */
    public function fill(string $markup, string $under, array $parts = []): string
    {
        preg_match_all('/\{\{([a-z0-9._-]+)\}\}/', $markup, $named);
        foreach ($named[1] as $key) {
            $parts['{{' . $key . '}}'] = $this->html($under . $key);
        }

        return strtr($markup, $parts);
    }

    /**
     * What this package itself says in English, whatever a site made of it: for a program that is told
     * the same thing in a protocol's plain ASCII.
     */
    public static function shippedEnglish(string $key): string
    {
        return self::shipped()[substr($key, strlen(self::MODULE))] ?? $key;
    }

    /**
     * Every text whose key begins with $under, by the rest of its key: what a page hands to its script,
     * or to its template.
     *
     * @param array<string, string|int|float> $params put into every text that has them
     * @return array<string, string>
     */
    public function under(string $under, array $params = []): array
    {
        $keys = array_map(static fn (string $key): string => self::MODULE . $key, array_keys(self::shipped()));
        try {
            $keys = array_merge(Translator::getCatalog()->keys(self::ENGLISH, $under), $keys);
        } catch (\Throwable) {
            // No catalog here: the shipped ones.
        }
        $texts = [];
        foreach ($keys as $key) {
            if (str_starts_with($key, $under)) {
                $texts[substr($key, strlen($under))] ??= self::filled($this->text($key), $params);
            }
        }

        return $texts;
    }

    /**
     * Why platform-user leaves an account as it is, or lets nobody work as its user.
     *
     * @param array<string, int|string> $params what the sentence names, as its exception carries it
     */
    public function why(AccountRefusal $refusal, array $params = []): string
    {
        return $this->say('os.users.refused.' . $refusal->value, $params, $refusal->message($params));
    }

    /**
     * The whole page in this language, from here on: its components, and what modules put on it, speak
     * the request's. Its addresses name no language, as none of the console's do: the site itself may
     * not speak it (SEMITEXA_OS_LOCALE), and the console's own answers read this person's setting again.
     */
    public function throughoutThePage(): self
    {
        LocaleContextStore::setLocale($this->lang());
        LocaleContextStore::setUrlPrefixEnabled(false);

        return $this;
    }

    /**
     * What $asked answers while the request speaks this language: a module says its column's name, or
     * what its button did, in the request's.
     *
     * @template T
     * @param \Closure(): T $asked
     * @return T
     */
    public function during(\Closure $asked): mixed
    {
        $before = LocaleContextStore::getLocale();
        LocaleContextStore::setLocale($this->lang());
        try {
            return $asked();
        } finally {
            LocaleContextStore::setLocale($before);
        }
    }

    /** For `<html lang>`: the language these texts are in, which is not the person's where the console has none in it. */
    public function lang(): string
    {
        return array_find([$this->language, LocaleContextStore::getFallbackLocale()], OsLanguages::hasWords(...)) ?? self::ENGLISH;
    }

    /** A moment, in UTC, as the language writes it: "24 Dec 2026, 15:04 UTC". */
    public function when(\DateTimeImmutable $at): string
    {
        return $this->written($at, 'd MMM y, HH:mm', 'j M Y, H:i') . ' UTC';
    }

    /** Its day in UTC, where the hour does not matter: "24 Dec 2026". */
    public function day(\DateTimeImmutable $at): string
    {
        return $this->written($at, 'd MMM y', 'j M Y');
    }

    /** The day of a person's calendar, in the time zone the moment is told in: "Sat, 27 Dec", and inside a sentence "27 December". */
    public function calendarDay(\DateTimeImmutable $at, bool $inSentence = false): string
    {
        $day = new \DateTimeImmutable($at->format('Y-m-d'), new \DateTimeZone('UTC'));

        return $inSentence ? $this->written($day, 'd MMMM', 'j F') : $this->written($day, 'EEE, d MMM', 'D, j M');
    }

    /** From one moment to another, in UTC: "24 Dec 2026, 15:04 – 16:04 UTC", with the second day where it is another. */
    public function span(\DateTimeImmutable $from, \DateTimeImmutable $until): string
    {
        $end = $this->day($from) === $this->day($until)
            ? $until->setTimezone(new \DateTimeZone('UTC'))->format('H:i') . ' UTC'
            : $this->when($until);

        return substr($this->when($from), 0, -strlen(' UTC')) . ' – ' . $end;
    }

    /** @param string $english the same for date(), which knows no other language */
    private function written(\DateTimeImmutable $at, string $pattern, string $english): string
    {
        $at = $at->setTimezone(new \DateTimeZone('UTC'));
        $said = false;
        if ($this->lang() !== self::ENGLISH && class_exists(\IntlDateFormatter::class)) {
            $this->dates[$pattern] ??= new \IntlDateFormatter($this->lang(), \IntlDateFormatter::NONE, \IntlDateFormatter::NONE, 'UTC', null, $pattern);
            $said = $this->dates[$pattern]->format($at);
        }

        return $said === false ? $at->format($english) : $said;
    }

    /**
     * Titles for a person to look through: by the alphabet, not by bytes, which put "І" before "А" and
     * "Ґ" after "Я".
     *
     * @param array<string, string> $titles
     * @return array<string, string> each under the key it had
     */
    public static function sorted(array $titles): array
    {
        if (class_exists(\Collator::class)) {
            new \Collator('root')->asort($titles);
        } else {
            asort($titles);
        }

        return $titles;
    }

    public static function escaped(string|int|float $text): string
    {
        return htmlspecialchars((string) $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** The text as it is written, its placeholders still in it. */
    private function text(string $key, ?string $english = null): string
    {
        try {
            $translator = Translator::getService();
            foreach (array_unique([$this->language, self::ENGLISH]) as $language) {
                $text = $translator->trans($key, [], $language);
                if ($text !== $key) {
                    return $text;
                }
            }
        } catch (\Throwable) {
            // No translator in this process: the English below.
        }

        $own = str_starts_with($key, self::MODULE) ? self::shipped()[substr($key, strlen(self::MODULE))] ?? null : null;

        return $own ?? $english ?? $key;
    }

    /**
     * In one pass: a value that itself reads like a placeholder stays what the person typed.
     *
     * @param array<string, string|int|float> $params
     */
    private static function filled(string $text, array $params): string
    {
        $values = [];
        foreach ($params as $name => $value) {
            $values['{{' . $name . '}}'] = (string) $value;
        }

        return strtr($text, $values);
    }

    /** @return array<string, string> */
    private static function shipped(): array
    {
        if (self::$shipped !== null) {
            return self::$shipped;
        }
        $texts = [];
        $read = json_decode((string) file_get_contents(dirname(__DIR__) . '/View/locales/en.json'), true);
        foreach (is_array($read) ? $read : [] as $key => $text) {
            if (is_string($text)) {
                $texts[(string) $key] = $text;
            }
        }

        return self::$shipped = $texts;
    }
}
