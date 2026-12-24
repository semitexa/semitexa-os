<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Service;

/**
 * What the OS says back, in the language the operator chose.
 *
 * The console shell has been translated for a while; the replies its SKILLS
 * produce were not. A Ukrainian operator could ask "перемкни на світлу тему" in
 * their own words, have it understood, and be answered "Done — switched to
 * light mode." — the one part of the exchange that is a sentence rather than a
 * label was the part still stuck in English.
 *
 * ## Why every call carries its English text
 *
 * The fallback is not defensive clutter, it is the contract. Skills run in
 * places the shell does not — a queue consumer, a CLI tick, a worker that never
 * booted the translator — and the translator answers a missing catalog by
 * handing back THE KEY. A chat reply of `os.replies.theme.dark` is worse than an
 * untranslated sentence: the shell can fall back to inline English for a
 * label, but a reply is the whole answer.
 *
 * So the English lives here as the last resort and the catalogs improve on it.
 * With no i18n at all, behaviour is byte-identical to before this existed.
 *
 * The lookup itself is {@see OsWords}'s, the same one a page's texts and the
 * shell's own go through: a language with no catalog falls through to English
 * rather than to the raw key.
 */
final class OsReplies
{
    private const PREFIX = 'os.replies.';

    /**
     * @param array<string, string|int|float> $params placeholders by bare name,
     *        e.g. ['title' => 'Roadmap'] for a catalog entry reading `{{title}}`
     * @param string $fallback the English sentence, in the same `{{name}}` form,
     *        used when nothing better resolves
     */
    public static function say(string $key, array $params, string $fallback): string
    {
        return self::resolve(self::PREFIX . $key, $params, $fallback);
    }

    /**
     * The same bargain for a key that is not a chat reply: catalog(language),
     * then catalog(en), then the caller's English, and never the raw key.
     * {@see OsSkillText} uses it for the launcher.
     *
     * @param array<string, string|int|float> $params
     */
    public static function resolve(string $full, array $params, string $fallback): string
    {
        return OsWords::ofConsole()->say($full, $params, $fallback);
    }
}
