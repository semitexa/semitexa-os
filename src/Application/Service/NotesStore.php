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
    /** A note is prose, not a file store: 64 KiB is many pages. */
    public const MAX_BYTES = 65536;

    private const MODULE = 'os';
    private const KEY = 'notes';

    /** Beside the note, which stays the plain text it always was: {text, turns}, the last save and the number each page's last one had. */
    private const LAST_SAVE = 'notes_last_save';

    /** So many pages' numbers are kept, of those that saved last. */
    private const PAGES = 8;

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

    /**
     * Keep the text as the current person's note.
     *
     * A window that closes while a save is on its way sends the last words beside it, and the two may
     * come, and be written, in either order. So a page numbers its saves, and one that comes after a
     * later one of its page is left out. Saves of different pages count as they come.
     *
     * @param string $page an id the page made for itself; '' for one that does not number its saves
     * @throws \InvalidArgumentException when the text is longer than {@see MAX_BYTES}
     */
    public function write(string $text, string $page = '', int $turn = 0): void
    {
        self::refuseTooLong($text);
        if ($page === '') {
            OsPersonalSetting::write($this->settings(), self::MODULE, self::KEY, $text);

            return;
        }
        $page = substr(hash('sha256', $page), 0, 16);
        $taken = false;
        for ($try = 0; $try < self::TRIES; $try++) {
            /** @var array{text: string, turns: array<string, int>}|null $last */
            $last = OsPersonalSetting::read($this->settings(), self::MODULE, self::LAST_SAVE, sharedDefault: false);
            if (!$taken) {
                $turns = $last['turns'] ?? [];
                if (($turns[$page] ?? $turn) > $turn) {
                    return; // overtaken on its way
                }
                $turns = array_slice([$page => $turn] + $turns, 0, self::PAGES, true);
                $taken = $this->takeSave($last, ['text' => $text, 'turns' => $turns]);
            } elseif (!isset($last['text'])) {
                return; // the account went meanwhile, and all it had with it
            } else {
                // The note says what the last save says. This one may have been overtaken since it was
                // taken, and whoever writes the note looks again after it.
                OsPersonalSetting::write($this->settings(), self::MODULE, self::KEY, $last['text']);
                if ($this->takeSave($last, $last)) {
                    return;
                }
            }
        }

        throw new \RuntimeException('The note was not kept: other saves of it came all the time.');
    }

    /**
     * Keep the text an older version left in this browser, if {@see mayAdoptDeviceNote()} still holds:
     * the page was told so when it was made, and there may be a note by now. False: nothing was written.
     *
     * @throws \InvalidArgumentException when the text is longer than {@see MAX_BYTES}
     */
    public function adopt(string $text): bool
    {
        self::refuseTooLong($text);

        return $this->mayAdoptDeviceNote()
            && OsPersonalSetting::claim($this->settings(), $this->claims, self::MODULE, self::KEY, null, $text);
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

    /**
     * @param array{text: string, turns: array<string, int>}|null $last
     * @param array{text: string, turns: array<string, int>} $save
     */
    private function takeSave(?array $last, array $save): bool
    {
        return OsPersonalSetting::claim($this->settings(), $this->claims, self::MODULE, self::LAST_SAVE, $last, $save);
    }

    private static function refuseTooLong(string $text): void
    {
        if (strlen($text) > self::MAX_BYTES) {
            throw new \InvalidArgumentException(OsWords::ofConsole()->say('os.notes.refused.too-long', ['size' => intdiv(self::MAX_BYTES, 1024)]));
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
