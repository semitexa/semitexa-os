<?php

declare(strict_types=1);

namespace Semitexa\Os\Tests\Unit\Service;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Os\Application\Service\InputHotkey;
use Semitexa\Os\Application\Service\InputLayoutStore;
use Semitexa\Platform\Settings\Domain\Contract\SettingsStoreInterface;

/**
 * The layout store guards the invariants the shell relies on: the pass-through
 * fallback can never be removed (a broken layout must not lock the user out of
 * typing), the active layout is always an enabled one, and corrupt stored
 * JSON degrades to the fallback instead of exploding the boot payload.
 */
final class InputLayoutStoreTest extends TestCase
{
    private InputLayoutStore $store;
    private SettingsStoreInterface $settings;

    protected function setUp(): void
    {
        $this->store = new InputLayoutStore();
        $this->settings = $this->inMemorySettings();
        (new \ReflectionProperty(InputLayoutStore::class, 'settings'))->setValue($this->store, $this->settings);
    }

    #[Test]
    public function a_fresh_install_has_the_pass_through_layout_active_and_the_default_hotkey(): void
    {
        $state = $this->store->state();

        self::assertSame(['en'], array_column($state['layouts'], 'code'));
        self::assertSame('en', $state['active']);
        self::assertSame('Alt+Shift', $state['hotkey_label']);
    }

    #[Test]
    public function adding_a_layout_is_idempotent_and_preserves_order(): void
    {
        $this->store->add('de');
        $this->store->add('uk');
        self::assertSame('Deutsch', $this->store->add('de'));

        self::assertSame(['en', 'de', 'uk'], $this->store->enabledCodes());
    }

    #[Test]
    public function an_unknown_code_is_refused_with_the_supported_list(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/Supported:.*Deutsch \(de\)/');

        $this->store->add('xx');
    }

    #[Test]
    public function the_fallback_layout_cannot_be_removed(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->store->remove('en');
    }

    #[Test]
    public function removing_the_active_layout_falls_back_to_pass_through(): void
    {
        $this->store->add('de');
        $this->store->setActive('de');

        $this->store->remove('de');

        self::assertSame(['en'], $this->store->enabledCodes());
        self::assertSame('en', $this->store->activeCode());
    }

    #[Test]
    public function only_an_enabled_layout_can_become_active(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->store->setActive('de'); // in the catalog, but not enabled
    }

    #[Test]
    public function the_hotkey_persists_and_survives_layout_changes(): void
    {
        $combo = InputHotkey::parse('Ctrl+Space');
        self::assertNotNull($combo);
        $this->store->setHotkey($combo);

        $this->store->add('uk');
        $this->store->setActive('uk');

        self::assertSame('Ctrl+Space', $this->store->hotkey()->label());
    }

    #[Test]
    public function corrupt_stored_json_degrades_to_the_fallback_state(): void
    {
        $this->settings->set('os', 'input_layouts', '{not json');

        $state = $this->store->state();

        self::assertSame(['en'], array_column($state['layouts'], 'code'));
        self::assertSame('en', $state['active']);
    }

    #[Test]
    public function a_stored_code_that_left_the_catalog_is_dropped_silently(): void
    {
        $this->settings->set('os', 'input_layouts', (string) json_encode([
            'layouts' => ['en', 'zz', 'de'],
            'active' => 'zz',
            'hotkey' => ['modifiers' => ['alt', 'shift'], 'key' => null],
        ]));

        self::assertSame(['en', 'de'], $this->store->enabledCodes());
        self::assertSame('en', $this->store->activeCode());
    }

    #[Test]
    public function state_carries_full_keymaps_for_the_shell(): void
    {
        $this->store->add('uk');

        $state = $this->store->state();
        $uk = null;
        foreach ($state['layouts'] as $layout) {
            if ($layout['code'] === 'uk') {
                $uk = $layout;
            }
        }

        self::assertNotNull($uk);
        self::assertSame('й', $uk['keymap']['normal']['KeyQ']);
    }

    /** Minimal in-memory settings double — the store only uses get/set. */
    /**
     * tk-os-layout-activation-keeps-a-removal: switching layouts writes the active code alone. This
     * request's store answers from what it read first, as a request-local cache does; the removal
     * another request made meanwhile is in the shared store.
     */
    #[Test]
    public function switching_layouts_never_puts_back_a_layout_removed_meanwhile(): void
    {
        $this->store->add('uk');
        $this->store->add('de');
        $shared = $this->settings;
        $cached = new class ($shared) implements SettingsStoreInterface {
            /** @var array<string, mixed> */
            private array $seen = [];

            public function __construct(private SettingsStoreInterface $shared) // @phpstan-ignore semitexa.injectionViaConstructor
            {
            }

            public function get(string $moduleKey, string $key): mixed
            {
                return array_key_exists($key, $this->seen) ? $this->seen[$key] : ($this->seen[$key] = $this->shared->get($moduleKey, $key));
            }

            public function getForUser(string $moduleKey, string $key, string $userId): mixed { return $this->shared->getForUser($moduleKey, $key, $userId); }
            public function set(string $moduleKey, string $key, mixed $value): void { $this->seen[$key] = $value; $this->shared->set($moduleKey, $key, $value); }
            public function setForUser(string $moduleKey, string $key, mixed $value, string $userId): void { $this->shared->setForUser($moduleKey, $key, $value, $userId); }
            public function claim(string $moduleKey, string $key, mixed $expected, mixed $next): bool { return false; }
            /** @return array<string, mixed> */
            public function getAll(string $moduleKey): array { return []; }
            /** @return array<string, mixed> */
            public function getAllForUser(string $moduleKey, string $userId): array { return []; }
            public function remove(string $moduleKey, string $key): void {}
            public function removeForUser(string $moduleKey, string $key, string $userId): void {}
            public function has(string $moduleKey, string $key): bool { return false; }
            public function hasForUser(string $moduleKey, string $key, string $userId): bool { return false; }
        };
        $request = new InputLayoutStore();
        (new \ReflectionProperty(InputLayoutStore::class, 'settings'))->setValue($request, $cached);
        self::assertContains('de', $request->enabledCodes(), 'this request read the list with de');

        $this->store->remove('de'); // another request
        $request->setActive('uk');

        self::assertSame(['en', 'uk'], $this->store->enabledCodes(), 'the removal stays');
        self::assertSame('uk', $this->store->activeCode());
    }

    /** Review, os#70: the list is written first, so a removal cut short leaves the active layout as it was. */
    #[Test]
    public function a_removal_cut_short_before_the_list_changes_nothing_that_shows(): void
    {
        $this->store->add('uk');
        $this->store->setActive('uk');
        $shared = $this->settings;
        $failing = new class ($shared) implements SettingsStoreInterface {
            public function __construct(private SettingsStoreInterface $shared) // @phpstan-ignore semitexa.injectionViaConstructor
            {
            }

            public function get(string $moduleKey, string $key): mixed { return $this->shared->get($moduleKey, $key); }
            public function getForUser(string $moduleKey, string $key, string $userId): mixed { return $this->shared->getForUser($moduleKey, $key, $userId); }
            public function set(string $moduleKey, string $key, mixed $value): void
            {
                if ($key === 'input_layouts') {
                    throw new \RuntimeException('the list write failed');
                }
                $this->shared->set($moduleKey, $key, $value);
            }
            public function setForUser(string $moduleKey, string $key, mixed $value, string $userId): void { $this->shared->setForUser($moduleKey, $key, $value, $userId); }
            public function claim(string $moduleKey, string $key, mixed $expected, mixed $next): bool { return false; }
            /** @return array<string, mixed> */
            public function getAll(string $moduleKey): array { return []; }
            /** @return array<string, mixed> */
            public function getAllForUser(string $moduleKey, string $userId): array { return []; }
            public function remove(string $moduleKey, string $key): void {}
            public function removeForUser(string $moduleKey, string $key, string $userId): void {}
            public function has(string $moduleKey, string $key): bool { return false; }
            public function hasForUser(string $moduleKey, string $key, string $userId): bool { return false; }
        };
        $request = new InputLayoutStore();
        (new \ReflectionProperty(InputLayoutStore::class, 'settings'))->setValue($request, $failing);

        try {
            $request->remove('uk');
            self::fail('remove');
        } catch (\RuntimeException) {
        }

        self::assertSame(['en', 'uk'], $this->store->enabledCodes());
        self::assertSame('uk', $this->store->activeCode(), 'still the layout the person chose');
    }

    /** Review, os#70: a switch made right after a removal's list is saved is not overwritten by that removal. */
    #[Test]
    public function a_switch_made_during_a_removal_stays(): void
    {
        $this->store->add('uk');
        $this->store->add('de');
        $this->store->setActive('de');
        $shared = $this->settings;
        $other = $this->store;
        $hooked = new class ($shared, $other) implements SettingsStoreInterface {
            public function __construct(private SettingsStoreInterface $shared, private InputLayoutStore $other) // @phpstan-ignore semitexa.injectionViaConstructor
            {
            }

            public function get(string $moduleKey, string $key): mixed { return $this->shared->get($moduleKey, $key); }
            public function getForUser(string $moduleKey, string $key, string $userId): mixed { return $this->shared->getForUser($moduleKey, $key, $userId); }
            public function set(string $moduleKey, string $key, mixed $value): void
            {
                $this->shared->set($moduleKey, $key, $value);
                if ($key === 'input_layouts') {
                    $this->other->setActive('uk'); // another request, once the list is saved
                }
            }
            public function setForUser(string $moduleKey, string $key, mixed $value, string $userId): void { $this->shared->setForUser($moduleKey, $key, $value, $userId); }
            public function claim(string $moduleKey, string $key, mixed $expected, mixed $next): bool { return false; }
            /** @return array<string, mixed> */
            public function getAll(string $moduleKey): array { return []; }
            /** @return array<string, mixed> */
            public function getAllForUser(string $moduleKey, string $userId): array { return []; }
            public function remove(string $moduleKey, string $key): void {}
            public function removeForUser(string $moduleKey, string $key, string $userId): void {}
            public function has(string $moduleKey, string $key): bool { return false; }
            public function hasForUser(string $moduleKey, string $key, string $userId): bool { return false; }
        };
        $request = new InputLayoutStore();
        (new \ReflectionProperty(InputLayoutStore::class, 'settings'))->setValue($request, $hooked);

        $request->remove('de');

        self::assertSame(['en', 'uk'], $this->store->enabledCodes());
        self::assertSame('uk', $this->store->activeCode());
    }

    /** Review, os#70: a switch that landed while the layout was off does not make it active when it is enabled again. */
    #[Test]
    public function enabling_a_layout_again_does_not_make_it_active(): void
    {
        $this->store->add('uk');
        $this->store->add('de');
        $this->store->setActive('uk');
        $this->store->remove('de');
        $this->settings->set('os', 'input_layout_active', 'de'); // a switch checked before the removal, written after it
        self::assertSame('en', $this->store->activeCode());

        $this->store->add('de');

        self::assertSame('en', $this->store->activeCode());
    }

    /** A record written before the active code and the hotkey had keys of their own is still read. */
    #[Test]
    public function a_record_from_before_still_gives_its_active_layout_and_hotkey(): void
    {
        $this->settings->set('os', 'input_layouts', (string) json_encode(['layouts' => ['en', 'uk'], 'active' => 'uk', 'hotkey' => ['modifiers' => ['ctrl'], 'key' => 'Space']]));

        self::assertSame('uk', $this->store->activeCode());
        self::assertSame('Ctrl+Space', $this->store->hotkey()->label());
    }

    private function inMemorySettings(): SettingsStoreInterface
    {
        return new class implements SettingsStoreInterface {
            /** @var array<string, mixed> */
            private array $data = [];

            public function get(string $moduleKey, string $key): mixed
            {
                return $this->data[$moduleKey . '/' . $key] ?? null;
            }

            public function getForUser(string $moduleKey, string $key, string $userId): mixed
            {
                return null;
            }

            public function set(string $moduleKey, string $key, mixed $value): void
            {
                $this->data[$moduleKey . '/' . $key] = $value;
            }

            public function setForUser(string $moduleKey, string $key, mixed $value, string $userId): void
            {
            }

            public function claim(string $moduleKey, string $key, mixed $expected, mixed $next): bool
            {
                if (($this->data[$moduleKey . '/' . $key] ?? null) === $expected) {
                    $this->data[$moduleKey . '/' . $key] = $next;

                    return true;
                }

                return false;
            }

            public function getAll(string $moduleKey): array
            {
                return [];
            }

            public function getAllForUser(string $moduleKey, string $userId): array
            {
                return [];
            }

            public function remove(string $moduleKey, string $key): void
            {
                unset($this->data[$moduleKey . '/' . $key]);
            }

            public function removeForUser(string $moduleKey, string $key, string $userId): void
            {
            }

            public function has(string $moduleKey, string $key): bool
            {
                return \array_key_exists($moduleKey . '/' . $key, $this->data);
            }

            public function hasForUser(string $moduleKey, string $key, string $userId): bool
            {
                return false;
            }
        };
    }
}
