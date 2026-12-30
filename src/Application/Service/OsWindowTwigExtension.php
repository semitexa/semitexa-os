<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Service;

use Semitexa\Core\Attribute\AsService;
use Semitexa\Core\Lifecycle\CurrentRequestStore;
use Semitexa\Core\Request;
use Semitexa\Core\Tool\AppWindow;
use Semitexa\Core\Tool\UnknownAppException;
use Semitexa\Platform\User\Application\Service\CurrentAppAccess;
use Semitexa\Ssr\Application\Service\Extension\TwigExtensionRegistry;
use Semitexa\Ssr\Application\Service\I18n\Translator;
use Semitexa\Ssr\Attribute\AsTwigExtension;

/**
 * `os_window()`: how the window a page stands in behaves, as its app's class declares it with
 * #[AppWindow], for layouts/window.html.twig. The page's address says which window that is: the
 * app by its entry path, and `?window=<name>` for one that is not the main one. The page of no app
 * stands in a window that declares nothing.
 */
#[AsService]
#[AsTwigExtension]
final class OsWindowTwigExtension
{
    public function registerFunctions(): void
    {
        TwigExtensionRegistry::registerFunction('os_window', [$this, 'window']);
    }

    /**
     * @return array{asksUnsaved: bool, saves: bool, reset: string, cancel: string, account: string} `reset` and
     *     `cancel`: what the button says, in the page's language; '' in a window without it. `account`: {@see OsAppHead::account()}
     */
    public function window(): array
    {
        $window = self::declared(CurrentRequestStore::get());
        $words = new OsWords(Translator::getLocale());
        $text = static fn (string $button, string $key): string => in_array($button, $window->buttons, true) ? $words->say($key) : '';

        return [
            'asksUnsaved' => $window->askUnsaved,
            'saves' => in_array('save', $window->buttons, true),
            'reset' => $text('reset', 'os.buttons.reset'),
            'cancel' => $text('cancel', 'os.buttons.cancel'),
            'account' => OsAppHead::account(),
        ];
    }

    private static function declared(?Request $request): AppWindow
    {
        $apps = CurrentAppAccess::catalog();
        try {
            $app = $request === null ? null : $apps->appAt($request->getPath());
        } catch (UnknownAppException) {
            $app = null; // the gate has refused it already: no page of it is drawn
        }

        return $request === null || $app === null ? new AppWindow() : $apps->window($app, $request->getQuery('window'));
    }
}
