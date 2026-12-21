<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Service;

use Semitexa\Core\Attribute\AsService;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Platform\Settings\Application\Service\SettingsStore;
use Semitexa\Platform\Settings\Domain\Contract\SettingsStoreInterface;

/**
 * Which keyboard layouts the OS has enabled, which one is active, and the
 * switch hotkey. Persisted like {@see OsPreferences} / {@see SkinStore}
 * (settings store, module 'os'). Only catalog codes are stored — keymaps come
 * from {@see InputLayoutCatalog} at read time, so shipped keymap fixes reach
 * existing installs without a data migration.
 *
 * English (pass-through) is always present and always first: with it removed
 * a broken custom layout could lock the user out of typing commands to fix it.
 */
#[AsService]
final class InputLayoutStore
{
    private const MODULE = 'os';
    private const KEY = 'input_layouts';
    /**
     * The active layout and the hotkey are kept apart from the list of enabled layouts: each is
     * written alone, so switching layouts never rewrites the list from an earlier read and undoes
     * a removal made meanwhile (tk-os-layout-activation-keeps-a-removal). A record written before
     * kept all three together; its 'active' and 'hotkey' are read when these keys hold nothing.
     */
    private const KEY_ACTIVE = 'input_layout_active';
    private const KEY_HOTKEY = 'input_layout_hotkey';
    private const FALLBACK = 'en';

    #[InjectAsReadonly]
    protected SettingsStoreInterface $settings;

    private ?InputLayoutCatalog $catalog = null;

    /**
     * The full client-facing state: enabled layouts (with keymaps), the active
     * code, and the hotkey — safe to hand straight to the shell.
     *
     * @return array{layouts: list<array{code: string, label: string, short: string, keymap: array{normal: array<string, string>, shift: array<string, string>, altgr: array<string, string>}}>, active: string, hotkey: array{modifiers: list<string>, key: string|null}, hotkey_label: string}
     */
    public function state(): array
    {
        $hotkey = $this->hotkey();

        return [
            'layouts' => array_values(array_filter(array_map(
                fn (string $code): ?array => $this->catalog()->get($code),
                $this->enabledCodes(),
            ))),
            'active' => $this->activeCode(),
            'hotkey' => $hotkey->toArray(),
            'hotkey_label' => $hotkey->label(),
        ];
    }

    /** @return list<string> enabled catalog codes, fallback layout always first */
    public function enabledCodes(): array
    {
        $raw = (array) ($this->raw()['layouts'] ?? []);
        $codes = [self::FALLBACK];
        foreach ($raw as $code) {
            if (is_string($code) && $code !== self::FALLBACK && $this->catalog()->has($code)) {
                $codes[] = $code;
            }
        }

        return $codes;
    }

    public function activeCode(): string
    {
        $active = $this->chosen(self::KEY_ACTIVE, 'active', static fn (mixed $v): mixed => $v);

        return is_string($active) && in_array($active, $this->enabledCodes(), true) ? $active : self::FALLBACK;
    }

    public function hotkey(): InputHotkey
    {
        $stored = $this->chosen(self::KEY_HOTKEY, 'hotkey', static fn (mixed $v): mixed => is_string($v) ? json_decode($v, true) : null);

        return is_array($stored) ? InputHotkey::fromArray($stored) : InputHotkey::default();
    }

    /**
     * Enable a catalog layout. Idempotent; returns the layout label.
     *
     * @throws \InvalidArgumentException on a code outside the catalog
     */
    public function add(string $code): string
    {
        $layout = $this->catalog()->get($code);
        if ($layout === null) {
            throw new \InvalidArgumentException('Unknown layout: ' . $code . '. Supported: ' . $this->catalog()->describeSupported() . '.');
        }
        $codes = $this->enabledCodes();
        if (!in_array($code, $codes, true)) {
            // A switch to it that landed while it was off would make it active again on enable
            // (review, os#70): what is active stays what it was. Written before the list, so an
            // interrupted add leaves nothing changed that shows.
            if ($this->chosen(self::KEY_ACTIVE, 'active', static fn (mixed $v): mixed => $v) === $code) {
                OsPersonalSetting::write($this->settings(), self::MODULE, self::KEY_ACTIVE, $this->activeCode());
            }
            $codes[] = $code;
        }
        $this->write($codes, $this->activeCode(), $this->hotkey());

        return $layout['label'];
    }

    /**
     * Disable a layout. The pass-through fallback cannot be removed. If the
     * removed layout was active, the fallback becomes active.
     *
     * @throws \InvalidArgumentException when asked to remove the fallback layout
     */
    public function remove(string $code): void
    {
        if ($code === self::FALLBACK) {
            throw new \InvalidArgumentException('The English (pass-through) layout is the safety fallback and cannot be removed.');
        }
        $codes = array_values(array_diff($this->enabledCodes(), [$code]));
        // The list alone (review, os#70): an active code no longer enabled already reads as the
        // fallback, and add() puts back what is active before enabling it again, so no reset of
        // the active key follows, which could overwrite a switch made meanwhile.
        $this->write($codes, $this->activeCode() === $code ? self::FALLBACK : $this->activeCode(), $this->hotkey());
    }

    /**
     * Persist the active layout (the shell reports mouse/hotkey switches here).
     *
     * @throws \InvalidArgumentException on a layout that is not enabled
     */
    public function setActive(string $code): void
    {
        if (!in_array($code, $this->enabledCodes(), true)) {
            throw new \InvalidArgumentException('Layout not enabled: ' . $code . '.');
        }
        // An account choosing on the site's list takes that list as its own first, as it always
        // did (review, os#70): what the site enables later no longer changes this account's layout.
        if (OsPersonalSetting::account() !== null && self::decoded(OsPersonalSetting::read($this->settings(), self::MODULE, self::KEY, false)) === []) {
            $this->write($this->enabledCodes(), $code, $this->hotkey());
        }
        // Then only the active code: the list is left as it is now, not as this request read it.
        OsPersonalSetting::write($this->settings(), self::MODULE, self::KEY_ACTIVE, $code);
    }

    public function setHotkey(InputHotkey $hotkey): void
    {
        OsPersonalSetting::write($this->settings(), self::MODULE, self::KEY_HOTKEY, (string) json_encode($hotkey->toArray(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /** @param list<string> $codes */
    private function write(array $codes, string $active, InputHotkey $hotkey): void
    {
        OsPersonalSetting::write($this->settings(), self::MODULE, self::KEY, (string) json_encode(
            ['layouts' => $codes, 'active' => $active, 'hotkey' => $hotkey->toArray()],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        ));
    }

    /**
     * The person's own value before the site's (review, os#70): their own key, then their own
     * combined record from before the keys were split, and only then, for the owner and admins,
     * the site's key and the site's combined record.
     *
     * @param \Closure(mixed): mixed $decode
     */
    private function chosen(string $key, string $field, \Closure $decode): mixed
    {
        $own = OsPersonalSetting::read($this->settings(), self::MODULE, $key, false);
        if (is_string($own) && $own !== '') {
            return $decode($own);
        }
        $ownRecord = self::decoded(OsPersonalSetting::read($this->settings(), self::MODULE, self::KEY, false));
        if (array_key_exists($field, $ownRecord)) {
            return $ownRecord[$field];
        }
        if (OsPersonalSetting::account() === null || !OsPersonalSetting::managesTheSite()) {
            return null;
        }
        $site = $this->settings()->get(self::MODULE, $key);
        if (is_string($site) && $site !== '') {
            return $decode($site);
        }

        return self::decoded($this->settings()->get(self::MODULE, self::KEY))[$field] ?? null;
    }

    /** @return array<mixed> */
    private static function decoded(mixed $value): array
    {
        $decoded = is_string($value) && $value !== '' ? json_decode($value, true) : null;

        return is_array($decoded) ? $decoded : [];
    }

    /** @return array<string, mixed> */
    private function raw(): array
    {
        $value = OsPersonalSetting::read($this->settings(), self::MODULE, self::KEY);
        if (!is_string($value) || $value === '') {
            return [];
        }
        $decoded = json_decode($value, true);

        return is_array($decoded) ? $decoded : [];
    }

    private function catalog(): InputLayoutCatalog
    {
        return $this->catalog ??= new InputLayoutCatalog();
    }

    private function settings(): SettingsStoreInterface
    {
        if (!isset($this->settings)) {
            $this->settings = new SettingsStore();
        }

        return $this->settings;
    }
}
