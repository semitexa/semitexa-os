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
        $value = OsPersonalSetting::read($this->settings(), self::MODULE, self::KEY);

        return is_string($value) ? $value : null;
    }

    /** @throws \InvalidArgumentException when the text is longer than {@see MAX_BYTES} */
    public function write(string $text): void
    {
        if (strlen($text) > self::MAX_BYTES) {
            throw new \InvalidArgumentException(OsWords::ofConsole()->say('os.notes.refused.too-long', ['size' => intdiv(self::MAX_BYTES, 1024)]));
        }
        OsPersonalSetting::write($this->settings(), self::MODULE, self::KEY, $text);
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

    private function settings(): SettingsStoreInterface
    {
        if (!isset($this->settings)) {
            $this->settings = new SettingsStore();
        }

        return $this->settings;
    }
}
