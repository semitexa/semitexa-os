<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Service;

use Semitexa\Core\Attribute\AsService;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Platform\Settings\Domain\Contract\SettingsStoreInterface;

/**
 * The app a site opens for people when they arrive at the shell (tk-osbase-product-branding,
 * scenario 2): a product on the shell lands its people in the product, not on a launcher.
 * Set by the site's owner or admin; opened only for a person whose own list holds it, so it
 * never offers anyone an app they could not open.
 */
#[AsService]
class OsHomeApp
{
    private const MODULE = 'os';
    private const KEY = 'home.app';

    /** An app name as the registry writes it; anything else is not an app. */
    private const NAME = '/^[A-Za-z0-9][A-Za-z0-9 ._:-]{0,99}$/D';

    /** Unset where it is built by hand without one: then no site has a home app. */
    #[InjectAsReadonly(optional: true)]
    protected SettingsStoreInterface $settings;

    /** The site's choice, '' when none. */
    public function chosen(): string
    {
        if (!isset($this->settings)) {
            return '';
        }
        try {
            $value = $this->settings->get(self::MODULE, self::KEY);
        } catch (\Throwable) {
            return ''; // the shell never fails over where it lands
        }

        return is_string($value) && preg_match(self::NAME, $value) === 1 ? $value : '';
    }

    /**
     * The app to open for someone whose apps are $apps: the site's choice when they hold it.
     *
     * @param list<string> $apps the names of the UI apps this person's list holds
     */
    public function for(array $apps): ?string
    {
        $chosen = $this->chosen();

        return $chosen !== '' && in_array($chosen, $apps, true) ? $chosen : null;
    }

    /** '' takes it away. */
    public function choose(string $app): void
    {
        if (!isset($this->settings)) {
            throw new \LogicException('No settings store: the home app cannot be kept.');
        }
        if ($app === '') {
            $this->settings->remove(self::MODULE, self::KEY);

            return;
        }
        if (preg_match(self::NAME, $app) !== 1) {
            throw new \InvalidArgumentException('That is not the name of an app.');
        }
        $this->settings->set(self::MODULE, self::KEY, $app);
    }
}
