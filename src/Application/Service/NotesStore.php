<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Service;

use Semitexa\Core\Attribute\AsService;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Platform\Settings\Application\Service\SettingsStore;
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

    #[InjectAsReadonly]
    protected SettingsStoreInterface $settings;

    /** The current person's note; null when they never saved one. */
    public function read(): ?string
    {
        return self::decode(OsPersonalSetting::read($this->settings(), self::MODULE, self::KEY))['text'];
    }

    /**
     * Keep $text as the current person's note.
     *
     * One page of the Notes app numbers its saves ($page, a random id per page
     * load, and $seq, rising): a save from the same page with a number no
     * higher than the one kept is older than what is stored, and is dropped.
     * Saves overlap when the window closes while one is still on its way (the
     * last edit goes with keepalive), and the older could otherwise land last.
     * A save from another page, or with no page, is newer by arrival.
     *
     * @return bool false when the save was older than the note kept, and dropped
     * @throws \InvalidArgumentException when the text is longer than {@see MAX_BYTES}
     */
    public function write(string $text, string $page = '', int $seq = 0): bool
    {
        if (strlen($text) > self::MAX_BYTES) {
            throw new \InvalidArgumentException(sprintf('A note holds at most %d KiB.', intdiv(self::MAX_BYTES, 1024)));
        }
        if ($page !== '') {
            // The value this write replaces: the person's own, never the site's they fall back to.
            $kept = self::decode(OsPersonalSetting::read($this->settings(), self::MODULE, self::KEY, sharedDefault: false));
            if ($kept['page'] === $page && $seq <= $kept['seq']) {
                return false;
            }
        }
        OsPersonalSetting::write(
            $this->settings(),
            self::MODULE,
            self::KEY,
            (string) json_encode(['text' => $text, 'page' => $page, 'seq' => $seq], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        );

        return true;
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

    /** @return array{text: ?string, page: string, seq: int} */
    private static function decode(mixed $stored): array
    {
        if (!is_string($stored)) {
            return ['text' => null, 'page' => '', 'seq' => 0];
        }
        $data = json_decode($stored, true);
        if (!is_array($data) || !is_string($data['text'] ?? null)) {
            // Not a note this store wrote: kept as plain text.
            return ['text' => $stored, 'page' => '', 'seq' => 0];
        }

        return [
            'text' => $data['text'],
            'page' => is_string($data['page'] ?? null) ? $data['page'] : '',
            'seq' => is_int($data['seq'] ?? null) ? $data['seq'] : 0,
        ];
    }

    private function settings(): SettingsStoreInterface
    {
        if (!isset($this->settings)) {
            $this->settings = new SettingsStore();
        }

        return $this->settings;
    }
}
