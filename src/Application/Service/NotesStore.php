<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Service;

use Semitexa\Core\Attribute\AsService;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Platform\Settings\Application\Service\SettingsStore;
use Semitexa\Platform\Settings\Domain\Contract\PersonalSettingClaimsInterface;
use Semitexa\Platform\Settings\Domain\Contract\SettingsStoreInterface;

/**
 * The Notes app's text, one per person.
 *
 * It was kept in the browser's localStorage under one key, so whoever signed
 * in next on the same device read the note of whoever wrote it. Now it is a
 * personal setting ({@see OsPersonalSetting}): each account has its own, and a
 * desktop whose sign-in is off keeps the site's. Only whoever the console
 * served before (the owner or an admin) falls back to that site note, so the
 * desktop's note is still theirs once sign-in is turned on; an editor or a
 * member never sees it.
 */
#[AsService]
final class NotesStore
{
    /** A note is prose, not a file store: 64 KiB is many pages. Two that go together may make one twice as long. */
    public const MAX_BYTES = 65536;

    private const MODULE = 'os';
    private const KEY = 'notes';

    /**
     * Beside the note, which stays the plain text it always was: {text, turns}, the last save and the number
     * each page's last one had. One that went under another page's note has {under} too: how many bytes of
     * the text are the other's.
     */
    private const LAST_SAVE = 'notes_last_save';

    /** So many pages' numbers are kept, of those that saved last: more than can save while one save is on its way. */
    private const PAGES = 64;

    /** Every one of them means that somebody else saved in the same moment. */
    private const TRIES = 100;

    #[InjectAsReadonly]
    protected SettingsStoreInterface $settings;

    #[InjectAsReadonly]
    protected PersonalSettingClaimsInterface $claims;

    /** The current person's note; null when they never saved one. */
    public function read(): ?string
    {
        $value = OsPersonalSetting::read($this->settings(), self::MODULE, self::KEY);

        return is_string($value) ? $value : null;
    }

    /**
     * Whose note this request reads and writes, as a mark that does not say who it is. A page keeps
     * the one it was made with and names it when it saves: it saves with the cookies the browser has
     * by then, and those are another account's once somebody else has signed in on it.
     */
    public function mark(): string
    {
        return substr(hash('sha256', self::MODULE . '/' . self::KEY . '/' . (OsPersonalSetting::account() ?? '')), 0, 32);
    }

    /** Which note this is, for a page that will say which one it changed; '' for none. */
    public static function version(?string $note): string
    {
        return $note === null ? '' : substr(hash('sha256', $note), 0, 16);
    }

    /**
     * Keep the text as the current person's note.
     *
     * A page open for long may have changed a note that is another by now, saved from another device. So it
     * says which one it changed ($over) and what it wrote there ($typed), and that goes under the note there is.
     * A page of an older version does not say, and its text is taken as it is.
     *
     * A window that closes while a save is on its way sends the last words beside it, and the two may
     * come, and be written, in either order. So a page numbers its saves, and one that comes after a
     * later one of its page is left out, while the page is among the {@see PAGES} that saved last. One of
     * a page not among them is taken: that is a window left open for long, and these are its newest words.
     * Saves of different pages count as they come.
     *
     * @param string $page an id the page made for itself; '' for one that does not number its saves
     * @param string|null $over the {@see version()} of the note the page changed
     * @param int $heard the last of its saves that the page has the answer to
     * @return string|null the note another page had saved meanwhile, which $typed went under; null: the text was kept
     * @throws \InvalidArgumentException when the text, or the note it would go under, is longer than {@see MAX_BYTES},
     *         and the text is no shorter form of a note that is longer already
     */
    public function write(string $text, string $page = '', int $turn = 0, ?string $over = null, string $typed = '', int $heard = 0): ?string
    {
        // A note that two went into may be longer than one: it can be changed as long as it does not grow.
        if (strlen($text) > self::MAX_BYTES && strlen($text) > strlen($this->read() ?? '')) {
            self::refuseTooLong($text);
        }

        return $this->save($text, $page, $turn, over: $over, typed: $typed, heard: $heard);
    }

    /** $typed after the note there is. The page does the same: js/notes-app.js. */
    public static function under(string $note, string $typed): string
    {
        return $note === '' || $typed === '' ? $note . $typed : "{$note}\n\n{$typed}";
    }

    /**
     * Keep a text of a page that found no note and has the one an older version left in this browser: that
     * one, or what became of it there. It goes over no note but the page's own: there may be another by now.
     *
     * @return string|null the note there is instead, and nothing was written; null: the text was kept
     * @throws \InvalidArgumentException when the text is longer than {@see MAX_BYTES}
     */
    public function adopt(string $text, string $page, int $turn): ?string
    {
        self::refuseTooLong($text);

        return OsPersonalSetting::managesTheSite() ? $this->save($text, $page, $turn, adopts: true) : $this->read() ?? '';
    }

    /**
     * Whether the Notes app may take the text an older version left in this
     * browser: only for whoever the console served before notes were a
     * person's own (the site's owner or an admin, or the desktop), and only
     * while they have no note, their own or the site's. An editor or a member never takes
     * it: on a shared device it is somebody else's.
     */
    public function mayAdoptDeviceNote(): bool
    {
        return OsPersonalSetting::managesTheSite() && $this->read() === null;
    }

    /** @return string|null another page's note, which $adopts does not go over and $typed went under; null: kept, or left out as overtaken */
    private function save(string $text, string $page, int $turn, bool $adopts = false, ?string $over = null, string $typed = '', int $heard = 0): ?string
    {
        // One that has no id is another page with every save.
        $page = substr(hash('sha256', $page === '' ? random_bytes(16) : $page), 0, 16);
        $taken = false;
        $another = null;
        for ($try = 0; $try < self::TRIES; $try++) {
            // Before the last save, which is kept before its note is written: a note alone is an older version's.
            $note = !$taken && ($adopts || $over !== null) ? $this->read() : null;
            /** @var array{text: string, turns: array<string, int>, under?: int}|null $last */
            $last = OsPersonalSetting::read($this->settings(), self::MODULE, self::LAST_SAVE, sharedDefault: false);
            if (!$taken) {
                $turns = $last['turns'] ?? [];
                $own = (string) array_key_first($turns) === $page;
                $note = $last['text'] ?? $note;
                if ($adopts && $note !== null && !$own) {
                    return $note;
                }
                if (($turns[$page] ?? $turn) > $turn) {
                    return null; // overtaken on its way
                }
                $another = match (true) {
                    $over === null, $note === null => null,
                    !$own => self::version($note) === $over ? null : $note,
                    // Its own went under another's note. While it has not heard of that, this one goes in its place.
                    default => isset($last['under']) && $turns[$page] > $heard ? substr($note, 0, $last['under']) : null,
                };
                $save = ['text' => $text, 'turns' => array_slice([$page => $turn] + $turns, 0, self::PAGES, true)];
                if ($another !== null) {
                    // The words of a window that has closed are nowhere else: they are refused only when one of the two is too long itself.
                    foreach ([$another, $typed] as $one) {
                        self::refuseTooLong($one, 'os.notes.refused.too-long-together');
                    }
                    $save = [...$save, 'text' => self::under($another, $typed), 'under' => strlen($another)];
                }
                $taken = $this->takeSave($last, $save);
            } elseif (!isset($last['text'])) {
                // The account went meanwhile, and all it had with it. So does what was written here since.
                if (($account = OsPersonalSetting::account()) !== null) {
                    $this->settings()->removeForUser(self::MODULE, self::KEY, $account);
                }

                return null;
            } else {
                // The note says what the last save says. This one may have been overtaken since it was
                // taken, and whoever writes the note looks again after it.
                OsPersonalSetting::write($this->settings(), self::MODULE, self::KEY, $last['text']);
                if ($this->takeSave($last, $last)) {
                    return $another;
                }
            }
        }

        throw new \RuntimeException('The note was not kept: other saves of it came all the time.');
    }

    /**
     * @param array{text: string, turns: array<string, int>, under?: int}|null $last
     * @param array{text: string, turns: array<string, int>, under?: int} $save
     */
    private function takeSave(?array $last, array $save): bool
    {
        return OsPersonalSetting::claim($this->settings(), $this->claims, self::MODULE, self::LAST_SAVE, $last, $save);
    }

    private static function refuseTooLong(string $text, string $why = 'os.notes.refused.too-long'): void
    {
        if (strlen($text) > self::MAX_BYTES) {
            throw new \InvalidArgumentException(OsWords::ofConsole()->say($why, ['size' => intdiv(self::MAX_BYTES, 1024)]));
        }
    }

    private function settings(): SettingsStoreInterface
    {
        if (!isset($this->settings)) {
            $this->settings = new SettingsStore();
        }

        return $this->settings;
    }
}
