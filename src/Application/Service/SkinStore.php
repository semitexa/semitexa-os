<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Service;

use Semitexa\Core\Attribute\AsService;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Platform\Settings\Application\Service\SettingsStore;
use Semitexa\Platform\Settings\Domain\Contract\SettingsStoreInterface;

/**
 * The active OS skin — a small set of themable shell variables the LLM skin
 * generator produced from a prompt. Persisted like OsPreferences (settings store,
 * module 'os'). The shell fetches {@see self::css()} via /os/skin and injects it
 * as a `:root{}` override, so the whole interface reskins live.
 *
 * Only the five tokenized shell variables are stored/emitted (see shell.css):
 * a colour-injection–safe whitelist.
 */
#[AsService]
final class SkinStore
{
    private const MODULE = 'os';
    private const KEY = 'skin';

    /** The site's look, written straight to the site by its owner or admin; see shareAsSiteDefault(). */
    private const SITE_KEY = 'site_skin';

    /** The only variables the shell is tokenized against — nothing else is emitted. */
    private const ALLOWED = ['--accent', '--accent-rgb', '--os-surface-rgb', '--os-text', '--os-bg'];

    #[InjectAsReadonly]
    protected SettingsStoreInterface $settings;

    /**
     * Persist a generated skin's DARK + LIGHT var-sets. The shell picks the block
     * matching the active `data-skin-mode`; $light may be empty for a dark-only skin.
     *
     * @param array<string, string> $dark
     * @param array<string, string> $light
     */
    public function set(array $dark, array $light = [], string $label = ''): void
    {
        OsPersonalSetting::write($this->settings(), self::MODULE, self::KEY, (string) json_encode(
            ['dark' => $this->clean($dark), 'light' => $this->clean($light), 'label' => $this->sanitize($label)],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        ));
    }

    /**
     * Keep only the whitelisted, sanitised shell vars.
     *
     * @param array<string, string> $vars
     * @return array<string, string>
     */
    private function clean(array $vars): array
    {
        $clean = [];
        foreach (self::ALLOWED as $k) {
            if (isset($vars[$k]) && is_string($vars[$k])) {
                $clean[$k] = $this->sanitize($vars[$k]);
            }
        }

        return $clean;
    }

    public function clear(): void
    {
        OsPersonalSetting::write($this->settings(), self::MODULE, self::KEY, '');
    }

    public function label(): string
    {
        $label = $this->raw()['label'] ?? '';

        return is_string($label) ? $label : '';
    }

    /**
     * The active skin's overrides: a `:root{}` (dark) block plus a
     * `:root[data-skin-mode="light"]{}` (light) block, or '' when no skin is set.
     * The shell injects this after the base tokens so it wins by source order.
     */
    public function css(): string
    {
        $raw = $this->raw();
        // Back-compat: pre-dual skins stored a single dark set under 'vars'.
        $dark = self::vars(is_array($raw['dark'] ?? null) ? $raw['dark'] : ($raw['vars'] ?? null));
        $light = self::vars($raw['light'] ?? null);

        return $this->block(':root', $dark) . $this->block(':root[data-skin-mode="light"]', $light);
    }

    /**
     * One `<selector>{ …vars… }` block, or '' if the set is empty.
     *
     * @param array<string, mixed> $vars
     */
    private function block(string $selector, array $vars): string
    {
        $lines = [];
        foreach (self::ALLOWED as $k) {
            if (isset($vars[$k]) && is_string($vars[$k]) && $vars[$k] !== '') {
                $lines[] = '  ' . $k . ': ' . $vars[$k] . ';';
            }
        }

        return $lines === [] ? '' : $selector . "{\n" . implode("\n", $lines) . "\n}\n";
    }

    /** @return array<string, mixed> */
    private function raw(): array
    {
        $mine = $this->mine();
        $own = self::decode($mine);
        if ($own !== []) {
            return $own;
        }
        if (OsPersonalSetting::account() === null) {
            // No account (a desktop whose sign-in is off): this skin is the console's own and
            // already everyone's. A site copy has no one to reach, and showing it would undo
            // a reset nobody could clear from Settings (review, os#66).
            return [];
        }
        $site = self::decode($this->settings()->get(self::MODULE, self::SITE_KEY));
        // A reset ('') is a choice: the site's look, or else the built-in one, never the old
        // console-wide skin (review, os#66).
        if ($site !== [] || $mine === '' || !OsPersonalSetting::managesTheSite()) {
            return $site;
        }

        // Last, the skin the whole console shared before skins were per person: the owner and
        // admins who never chose keep wearing it, as before, though it is not theirs to share.
        return self::decode($this->settings()->get(self::MODULE, self::KEY));
    }

    /**
     * The site's look (tk-osbase-product-branding): this person's own skin, copied by the site's
     * owner or admin, shown to everyone who has not picked one (or reset theirs). Its colours
     * only: the label of a generated skin is the prompt its author typed, and a member reads the
     * site's look (review, os#66). False when the one sharing has no skin of their own, and with
     * no account on the request: that skin is already the whole console's, there is nothing to share.
     */
    public function shareAsSiteDefault(): bool
    {
        $own = $this->own();
        if ($own === [] || OsPersonalSetting::account() === null) {
            return false;
        }
        $this->settings()->set(self::MODULE, self::SITE_KEY, (string) json_encode(
            ['dark' => $this->clean(self::vars(is_array($own['dark'] ?? null) ? $own['dark'] : ($own['vars'] ?? null))), 'light' => $this->clean(self::vars($own['light'] ?? null)), 'label' => ''],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        ));

        return true;
    }

    public function clearSiteDefault(): void
    {
        $this->settings()->remove(self::MODULE, self::SITE_KEY);
    }

    /** 'Shared' when the site has a look (or the label of one stored around the setter), null when none. */
    public function siteDefaultLabel(): ?string
    {
        $site = self::decode($this->settings()->get(self::MODULE, self::SITE_KEY));
        if ($site === []) {
            return null;
        }
        $label = is_string($site['label'] ?? null) ? $site['label'] : '';

        return $label !== '' ? $label : OsWords::ofConsole()->say('os.settings.look.unnamed');
    }

    /**
     * This person's own skin, [] for none or one they reset. Never the skin the console shared
     * before skins were per person: an owner with none of their own would share that one and
     * hide the site's look behind it (review, os#66).
     *
     * @return array<string, mixed>
     */
    private function own(): array
    {
        return self::decode($this->mine());
    }

    /** This person's stored row: null when they never chose, '' when they reset. */
    private function mine(): mixed
    {
        return OsPersonalSetting::read($this->settings(), self::MODULE, self::KEY, false);
    }

    /** @return array<string, mixed> */
    private static function decode(mixed $value): array
    {
        if (!is_string($value) || $value === '') {
            return [];
        }
        $d = json_decode($value, true);
        $out = [];
        foreach (is_array($d) ? $d : [] as $k => $v) {
            if (is_string($k)) {
                $out[$k] = $v;
            }
        }

        return $out;
    }

    /** @return array<string, string> the string variables of a stored set, nothing else */
    private static function vars(mixed $set): array
    {
        $out = [];
        foreach (is_array($set) ? $set : [] as $k => $v) {
            if (is_string($k) && is_string($v)) {
                $out[$k] = $v;
            }
        }

        return $out;
    }

    /** Strip anything that could break out of the `:root{ … }` declaration. */
    private function sanitize(string $v): string
    {
        $v = (string) preg_replace('/[{}<>;@]/', '', $v);
        // A colour, never a fetch: members wear what staff share, and url() in --os-bg would
        // have every member's browser call the address it names.
        if (preg_match('/url\s*\(|image(-set)?\s*\(|\\\\/i', $v) === 1) {
            return '';
        }

        return mb_substr(trim($v), 0, 400);
    }

    private function settings(): SettingsStoreInterface
    {
        if (!isset($this->settings)) {
            $this->settings = new SettingsStore();
        }

        return $this->settings;
    }
}
