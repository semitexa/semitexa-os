<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Service;

use Semitexa\Core\Attribute\AsService;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Platform\Settings\Application\Service\SettingsStore;
use Semitexa\Platform\Settings\Domain\Contract\PersonalSettingClaimsInterface;
use Semitexa\Platform\Settings\Domain\Contract\SettingsStoreInterface;

/**
 * The registry of OPEN dialog windows (UI-skills) for the session — the data
 * behind the Focus zone. A dialog is a persistent interactive surface raised by
 * a UI-skill; Focus shows the running ones (normal / minimized / maximized) and,
 * when all are minimized, just their icons.
 *
 * Persisted in the DB-backed settings store (module 'os', key 'dialogs', like
 * {@see SkinStore}/{@see OsSessionStore}) so the running set survives restarts
 * (ties to the Awakening State Snapshot) AND stays coherent across Swoole
 * workers. Best-effort — never let dialog bookkeeping break the loop.
 *
 * Each signed-in person keeps their own set, as a personal setting: one
 * shared set showed everyone which windows the others had open, and let them
 * close those (tk-os-console-private-per-user). With nobody signed in (a
 * desktop install whose sign-in is off) the site's one set is used.
 *
 * The set is one value, so every change is made to what is there at that moment
 * ({@see change()}): two clicks at once, or a minimize and a close, both count.
 *
 * @phpstan-type Dialog array{id:string,skill:string,title:string,icon:?string,entry:?string,state:string,parentId:?string,order:int,openedAt:string}
 */
#[AsService]
final class OpenDialogStore
{
    public const MAX_DIALOGS = 24;
    private const STATES = ['normal', 'minimized', 'maximized'];
    private const MODULE = 'os';
    private const KEY = 'dialogs';
    private const TRIES = 10;

    #[InjectAsReadonly]
    protected SettingsStoreInterface $settings;

    #[InjectAsReadonly]
    protected PersonalSettingClaimsInterface $claims;

    /**
     * Open a new dialog and return its descriptor. The oldest goes when there are too many.
     *
     * @return Dialog
     */
    public function open(string $skill, string $title, ?string $icon, ?string $entry, ?string $parentId = null): array
    {
        $dialog = $opened = self::descriptor($skill, $title, $icon, $entry, $parentId);
        $this->change(
            static function (array $dialogs) use ($dialog, &$opened): array {
                /** @var list<Dialog> $dialogs */
                $dialog['order'] = self::nextOrder($dialogs);
                $dialogs[] = $opened = $dialog;

                return array_slice($dialogs, -self::MAX_DIALOGS);
            },
        );

        return $opened;
    }

    /**
     * Open a dialog for a link followed in the window $parentId, or say why not. Closing a window
     * closes what it opened, so one still on its way would outlive it. And at the limit another
     * window, with what was typed in it, would go for a link.
     *
     * @return Dialog|string
     */
    public function openFrom(string $parentId, string $skill, string $title, ?string $icon, ?string $entry): array|string
    {
        $dialog = $opened = self::descriptor($skill, $title, $icon, $entry, $parentId);
        $refused = '';
        $this->change(
            static function (array $dialogs) use ($dialog, &$opened, &$refused, $parentId): ?array {
                /** @var list<Dialog> $dialogs */
                $refused = match (true) {
                    !in_array($parentId, array_column($dialogs, 'id'), true) => 'The window this was opened from is closed.',
                    count($dialogs) >= self::MAX_DIALOGS => 'Too many windows are open.',
                    default => '',
                };
                if ($refused !== '') {
                    return null;
                }
                $dialog['order'] = self::nextOrder($dialogs);
                $dialogs[] = $opened = $dialog;

                return $dialogs;
            },
        );

        return $refused === '' ? $opened : $refused;
    }

    /** @return Dialog */
    private static function descriptor(string $skill, string $title, ?string $icon, ?string $entry, ?string $parentId): array
    {
        return [
            'id' => 'dlg_' . bin2hex(random_bytes(5)),
            'skill' => $skill,
            'title' => $title,
            'icon' => $icon,
            'entry' => $entry,
            'state' => 'normal',
            'parentId' => $parentId,
            'order' => 1,
            'openedAt' => gmdate('c'),
        ];
    }

    /** @param list<Dialog> $dialogs */
    private static function nextOrder(array $dialogs): int
    {
        return max([0, ...array_map(static fn (array $d): int => $d['order'], $dialogs)]) + 1;
    }

    /**
     * @return list<Dialog>
     */
    public function list(): array
    {
        return $this->read();
    }

    /**
     * Change a dialog's window state (normal/minimized/maximized).
     *
     * @return Dialog|null the updated dialog, or null if not found / invalid state
     */
    public function setState(string $id, string $state): ?array
    {
        if (!in_array($state, self::STATES, true)) {
            return null;
        }

        $updated = null;
        $this->change(
            static function (array $dialogs) use (&$updated, $id, $state): ?array {
                /** @var list<Dialog> $dialogs */
                $updated = null;
                foreach ($dialogs as $i => $d) {
                    if ($d['id'] === $id) {
                        $dialogs[$i]['state'] = $state;
                        $updated = $dialogs[$i];

                        return $dialogs;
                    }
                }

                return null;
            },
        );

        return $updated;
    }

    /**
     * Close a dialog and every dialog opened from it, and from those.
     */
    public function close(string $id): void
    {
        $this->change(
            static function (array $dialogs) use ($id): array {
                /** @var list<Dialog> $dialogs */
                $closed = [$id];
                do {
                    $before = count($closed);
                    foreach ($dialogs as $d) {
                        if (in_array($d['parentId'], $closed, true) && !in_array($d['id'], $closed, true)) {
                            $closed[] = $d['id'];
                        }
                    }
                } while (count($closed) > $before);

                return array_values(array_filter($dialogs, static fn (array $d): bool => !in_array($d['id'], $closed, true)));
            },
        );
    }

    /**
     * Applies $change to the set as it is, again if someone else wrote meanwhile. Null: nothing to write.
     *
     * @param \Closure(list<Dialog>): (list<Dialog>|null) $change
     */
    private function change(\Closure $change): void
    {
        for ($try = 1; $try <= self::TRIES; $try++) {
            $stored = $this->stored();
            $dialogs = $change(self::decoded($stored));
            if ($dialogs === null) {
                return;
            }
            $value = (string) json_encode(['dialogs' => $dialogs], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if (!isset($this->claims)) {
                OsPersonalSetting::write($this->settings(), self::MODULE, self::KEY, $value);

                return;
            }
            if (OsPersonalSetting::claim($this->settings(), $this->claims, self::MODULE, self::KEY, $stored, $value)) {
                return;
            }
        }

        // Never written over the others, and never said to be done.
        throw new \RuntimeException('The open windows kept changing; nothing was written.');
    }

    /** @return list<Dialog> */
    private function read(): array
    {
        return self::decoded($this->stored());
    }

    private function stored(): mixed
    {
        // Windows never fall back to the set the site shared: they open and close all day.
        return OsPersonalSetting::read($this->settings(), self::MODULE, self::KEY, sharedDefault: false);
    }

    /** @return list<Dialog> */
    private static function decoded(mixed $raw): array
    {
        if (!is_string($raw) || $raw === '') {
            return [];
        }
        /** @var array{dialogs?: list<Dialog>}|null $data */
        $data = json_decode($raw, true);

        return $data['dialogs'] ?? [];
    }

    private function settings(): SettingsStoreInterface
    {
        if (!isset($this->settings)) {
            $this->settings = new SettingsStore();
        }

        return $this->settings;
    }
}
