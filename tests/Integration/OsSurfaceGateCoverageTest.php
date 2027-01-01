<?php

declare(strict_types=1);

namespace Semitexa\Os\Tests\Integration;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Application;
use Semitexa\Core\Container\ContainerFactory;
use Semitexa\Core\Discovery\AttributeDiscovery;
use Semitexa\Core\Discovery\BootDiagnostics;
use Semitexa\Core\Discovery\BootSeverity;
use Semitexa\Core\Discovery\BootWarning;
use Semitexa\Core\Tool\AppCatalog;
use Semitexa\Os\Application\Payload\Request\NotesSavePayload;
use Semitexa\Os\Domain\Contract\OsContentSurfaceInterface;
use Semitexa\Os\Domain\Contract\OsMemberSurfaceInterface;
use Semitexa\Os\Domain\Contract\OsOperatorSurfaceInterface;
use Semitexa\Os\Domain\Contract\OsStaffSurfaceInterface;
use Semitexa\Os\Domain\Contract\OsSurfacePayloadInterface;

/**
 * Every window mounted under /os/app is gated as a console surface.
 *
 * {@see \Semitexa\Os\Pipeline\OsAdminGate} closes the gap between "somebody is
 * signed in" and "an operator of THIS console is signed in", and it finds the
 * routes to close it on by asking whether the payload implements
 * {@see OsSurfacePayloadInterface}. A namespace check could not do that job: the
 * sibling app packages — tasks, files, music, tictactoe, cms — each mount their
 * own windows under /os/app from their own namespaces.
 *
 * That design has one weakness, and it is the reason this test exists: a new
 * app package satisfies the gate by DOING NOTHING, because a payload without the
 * marker is simply not gated. The hole is invisible in the package that opens it
 * — its routes work — and visible only from here, where every discovered route
 * can be seen at once. MEASURED when this was written: eight routes across five
 * packages were reachable without an operator, including one added the same day.
 */
final class OsSurfaceGateCoverageTest extends TestCase
{
    /**
     * Routes under /os/app that are deliberately NOT console surfaces.
     *
     * An entry here is a decision, not a suppression: each one is public on
     * purpose and says why. Adding a line is how a reviewer is made to look.
     *
     * @var array<string, string>
     */
    private const PUBLIC_BY_DESIGN = [
        // An article's images are part of the published page, so a reader who
        // never signs in must be able to load them. The handler answers only
        // for the cms:content collection and refuses every other asset.
        '/os/app/cms/media/{assetId}' => 'article images are served to anonymous readers',
    ];

    /** @var list<array<string, mixed>> */
    private array $routes;

    protected function setUp(): void
    {
        // Booting the Application runs route discovery through the same path a
        // production worker does, which is the only way to see routes belonging
        // to packages this one does not depend on.
        new Application();

        /** @var AttributeDiscovery $discovery */
        $discovery = ContainerFactory::get()->get(AttributeDiscovery::class);
        $discovery->initialize();

        $this->routes = $discovery->getRoutes();
        // A payload discovery could not read is left out of the routes with
        // only a boot warning, and every check below passed without it.
        $this->unread = array_values(array_map(
            static fn (BootWarning $w): string => "{$w->component}: {$w->message}",
            array_filter(
                BootDiagnostics::current()->getWarnings(),
                static fn (BootWarning $w): bool => $w->severity === BootSeverity::Skip
                    && ($w->component === 'ClassDiscovery' || str_starts_with($w->message, 'Payload ')),
            ),
        ));
    }

    /** @var list<string> */
    private array $unread = [];

    /** The checks below see only the routes discovery could read. */
    #[Test]
    public function discovery_read_every_payload(): void
    {
        self::assertSame([], $this->unread, "Discovery skipped these, so the gate checks never saw their routes:\n  - " . implode("\n  - ", $this->unread));
    }

    /**
     * Whether a route path is the console app mount or something under it.
     *
     * A bare `str_starts_with($path, '/os/app')` also claims `/os/application`
     * and `/os/appfoo` — different routes that would be dragged into this rule
     * by the accident of a shared prefix. The boundary is the segment, so the
     * mount itself and its descendants match and nothing else does.
     */
    private static function isConsolePath(string $path): bool
    {
        return $path === '/os/app' || str_starts_with($path, '/os/app/');
    }

    /**
     * The rule above is only as good as the set of routes it looks at, so the
     * boundary itself is pinned: a prefix match would have dragged
     * `/os/application` into a rule it has nothing to do with, and a route that
     * IS the mount would have to be matched exactly.
     */
    #[Test]
    public function the_console_path_boundary_is_a_segment_not_a_prefix(): void
    {
        $inside = ['/os/app', '/os/app/tasks', '/os/app/cms/media/{assetId}'];
        $outside = ['/os/application', '/os/appfoo', '/os/apps', '/os', '/os/login', '/osapp'];

        foreach ($inside as $path) {
            self::assertTrue(self::isConsolePath($path), $path . ' must be treated as a console route');
        }

        foreach ($outside as $path) {
            self::assertFalse(self::isConsolePath($path), $path . ' must NOT be treated as a console route');
        }
    }

    #[Test]
    public function every_os_app_route_is_a_console_surface(): void
    {
        $ungated = [];

        foreach ($this->routes as $route) {
            $path = (string) ($route['path'] ?? '');
            if (!self::isConsolePath($path)) {
                continue;
            }

            if (array_key_exists($path, self::PUBLIC_BY_DESIGN)) {
                continue;
            }

            $class = (string) ($route['class'] ?? '');
            if ($class === '' || !class_exists($class)) {
                continue; // a different test owns unreflectable routes
            }

            if (!is_subclass_of($class, OsSurfacePayloadInterface::class)) {
                $ungated[] = $path . '  [' . $class . ']';
            }
        }

        sort($ungated);

        self::assertSame(
            [],
            $ungated,
            "These /os/app routes are not gated as console surfaces. Implement "
            . OsSurfacePayloadInterface::class . " on the payload, or add the route to "
            . "PUBLIC_BY_DESIGN with the reason it is open:\n  - "
            . implode("\n  - ", $ungated),
        );
    }

    /**
     * Console surfaces that are part of no app: what the shell itself is made of, so no site turns
     * them off. Any other surface says its app with #[PartOfApp], or is served under the app's
     * entry path (tk-os-app-access); one that says nothing stays open when its app is off.
     *
     * @var list<string>
     */
    private const SHELL = [
        '/os/conversation', '/os/conversation/clear', '/os/dialog/close', '/os/dialog/open', '/os/dialog/state', '/os/dialogs',
        '/os/intent', '/os/pipeline', '/os/preferences', '/os/proactive', '/os/process/feed', '/os/process/list', '/os/process/report',
        '/os/skill', '/os/skin', '/os/snapshot', '/os/suggestions',
        '/os/weave/attach', '/os/weave/graph', '/os/weave/node/add', '/os/weave/node/remove', '/os/weave/node/save', '/os/weave/projects',
        // semitexa/webapps has no app to be part of yet (tk-apps-carry-their-app).
        '/os/webapp/open', '/os/webapp/remove', '/os/webapp/{id}', '/os/webapps',
    ];

    #[Test]
    public function every_console_surface_is_part_of_an_app_or_of_the_shell(): void
    {
        $apps = new AppCatalog();
        $loose = [];
        foreach ($this->routes as $route) {
            $class = is_string($route['class'] ?? null) ? $route['class'] : '';
            $path = is_string($route['path'] ?? null) ? $route['path'] : '';
            if ($class !== '' && class_exists($class) && is_subclass_of($class, OsSurfacePayloadInterface::class)
                && !in_array($path, self::SHELL, true) && $apps->appOf($class, $path) === null
            ) {
                $loose[] = $path . '  [' . $class . ']';
            }
        }
        self::assertSame([], array_values(array_unique($loose)));
        self::assertSame('Notes', $apps->appOf(NotesSavePayload::class, '/os/notes'), 'the catalog reads the attribute');
    }

    /** An essential app is one no site can turn off, and a package says it of itself: a new one is looked at here. */
    #[Test]
    public function the_apps_of_the_code_are_sound_and_only_settings_is_essential(): void
    {
        $apps = new AppCatalog();
        self::assertSame([], $apps->problems());
        self::assertSame(['Settings'], array_keys(array_filter($apps->apps(), static fn (array $app): bool => $app['app']->essential)));
    }

    /**
     * Console surfaces of the sibling app packages that do not yet say who
     * they are for. They are closed to members all the same (a surface with
     * no member marker is); each line goes when its package declares staff
     * or member. A route NOT listed here that declares nothing fails.
     *
     * @var array<class-string, string>
     */
    private const UNDECLARED_IN_SIBLINGS = [
        'Semitexa\\Files\\Application\\Payload\\Request\\FilesAppPayload' => 'the file manager is staff-only; semitexa/files declares it',
        'Semitexa\\WebApps\\Application\\Payload\\Request\\WebAppsListPayload' => 'adding and opening web apps is staff-only; semitexa/webapps declares it',
        'Semitexa\\WebApps\\Application\\Payload\\Request\\WebAppOpenPayload' => 'as above',
        'Semitexa\\WebApps\\Application\\Payload\\Request\\WebAppRemovePayload' => 'as above',
        'Semitexa\\WebApps\\Application\\Payload\\Request\\WebAppLaunchPayload' => 'as above',
    ];

    /**
     * Members are strangers, so every console surface says who it is for:
     * a route added without a word would otherwise be a decision nobody made.
     */
    #[Test]
    public function every_console_surface_declares_staff_or_member(): void
    {
        $undeclared = [];
        foreach ($this->routes as $route) {
            $class = is_string($route['class'] ?? null) ? $route['class'] : '';
            if ($class === '' || !class_exists($class) || !is_subclass_of($class, OsSurfacePayloadInterface::class)) {
                continue;
            }
            if (array_key_exists($class, self::UNDECLARED_IN_SIBLINGS) || self::declaresAudience($class)) {
                continue;
            }
            $undeclared[] = (is_string($route['path'] ?? null) ? $route['path'] : '') . '  [' . $class . ']';
        }
        $undeclared = array_values(array_unique($undeclared));
        sort($undeclared);
        self::assertSame(
            [],
            $undeclared,
            "These console surfaces say neither staff nor member. Implement " . OsStaffSurfaceInterface::class
            . " (or the content or operator marker) for staff, or " . OsMemberSurfaceInterface::class
            . " if a member may open it:\n  - " . implode("\n  - ", $undeclared),
        );
    }

    /** A line in the list above whose package has since declared it is stale. */
    #[Test]
    public function the_undeclared_list_names_only_undeclared_surfaces(): void
    {
        foreach (array_keys(self::UNDECLARED_IN_SIBLINGS) as $class) {
            if (!class_exists($class)) {
                // Absent with its package is fine; absent while its package
                // serves routes means it was renamed or removed: a stale line.
                self::assertFalse($this->servesRoutesFrom(self::packageNamespace($class)), $class . ' is gone from an installed package: remove it from UNDECLARED_IN_SIBLINGS');
                continue;
            }
            self::assertTrue($this->servesRoute($class), $class . ' serves no route now: remove it from UNDECLARED_IN_SIBLINGS');
            self::assertFalse(self::declaresAudience($class), $class . ' declares itself now: remove it from UNDECLARED_IN_SIBLINGS');
        }
    }

    /** "Semitexa\\Files\\Application\\..." -> "Semitexa\\Files\\": the package a class belongs to. */
    private static function packageNamespace(string $class): string
    {
        $parts = explode('\\', $class);

        return $parts[0] . '\\' . ($parts[1] ?? '') . '\\';
    }

    /** Whether discovery found a route this class serves. */
    private function servesRoute(string $class): bool
    {
        foreach ($this->routes as $route) {
            if (($route['class'] ?? null) === $class) {
                return true;
            }
        }

        return false;
    }

    /** Whether discovery found any route served by a class of this namespace: the package is installed. */
    private function servesRoutesFrom(string $namespace): bool
    {
        foreach ($this->routes as $route) {
            if (is_string($route['class'] ?? null) && str_starts_with($route['class'], $namespace)) {
                return true;
            }
        }

        return false;
    }

    /** Whether a surface says it is for staff (staff, content, operator) or for members. */
    private static function declaresAudience(string $class): bool
    {
        $implements = class_implements($class);

        return $implements !== false && array_intersect(
            [OsStaffSurfaceInterface::class, OsContentSurfaceInterface::class, OsOperatorSurfaceInterface::class, OsMemberSurfaceInterface::class],
            $implements,
        ) !== [];
    }

    /**
     * Routes under /os, outside /os/app, that are deliberately NOT console
     * surfaces: the door and the page that sends a visitor to it. The web-app
     * routes (/os/webapps, /os/webapp/...) were public with no marker, and the
     * /os/app rule above could not see them.
     *
     * @var array<string, string>
     */
    private const DOOR = [
        \Semitexa\Os\Application\Payload\Request\OsShellPayload::class => 'the shell page redirects an anonymous visitor to the sign-in form',
        \Semitexa\Os\Application\Payload\Request\OsLoginPayload::class => 'the sign-in form',
        \Semitexa\Os\Application\Payload\Request\OsLoginSubmitPayload::class => 'its submit',
        \Semitexa\Os\Application\Payload\Request\OsLogoutPayload::class => 'signing out',
        \Semitexa\Os\Application\Payload\Request\ActEnterPayload::class => 'an owner\'s one-time link to a user\'s site, where they are nobody yet',
        \Semitexa\Os\Application\Payload\Request\ActLeavePayload::class => 'the way back from acting as a user',
        // Self-registration: a visitor without an account. 404 until the site opens it.
        \Semitexa\Os\Application\Payload\Request\OsSignUpPayload::class => 'the sign-up form',
        \Semitexa\Os\Application\Payload\Request\OsSignUpSubmitPayload::class => 'its submit',
        \Semitexa\Os\Application\Payload\Request\OsSignUpConfirmPayload::class => 'the page the mailed link opens',
        \Semitexa\Os\Application\Payload\Request\OsSignUpConfirmSubmitPayload::class => 'its submit',
        // Signing in through a provider: a visitor too. Nothing is offered until the project sets one up.
        \Semitexa\Os\Application\Payload\Request\OsExternalSignInPayload::class => 'the way to the provider; to add one to an account it asks for its session itself',
        \Semitexa\Os\Application\Payload\Request\OsExternalSignInCallbackPayload::class => 'the way back: nobody without the state of this browser',
        \Semitexa\Os\Application\Payload\Request\OsConnectPayload::class => 'whether an account is theirs, which they have to prove',
        \Semitexa\Os\Application\Payload\Request\OsConnectSubmitPayload::class => 'the answer, with the proof',
    ];

    #[Test]
    public function every_os_route_beyond_the_door_is_a_console_surface(): void
    {
        $ungated = [];
        foreach ($this->routes as $route) {
            $path = (string) ($route['path'] ?? '');
            $class = (string) ($route['class'] ?? '');
            // By class, not path: the door's paths come from the environment.
            if (!($path === '/os' || str_starts_with($path, '/os/')) || self::isConsolePath($path) || array_key_exists($class, self::DOOR)) {
                continue;
            }
            if ($class !== '' && class_exists($class) && !is_subclass_of($class, OsSurfacePayloadInterface::class)) {
                $ungated[] = $path . '  [' . $class . ']';
            }
        }
        sort($ungated);

        self::assertSame([], $ungated, "These /os routes are not gated as console surfaces:\n  - " . implode("\n  - ", array_unique($ungated)));
    }

    /**
     * The gate is a second lock, not the only one: a surface must also require
     * authentication in the first place, or an anonymous request never reaches
     * the listener that would turn it away.
     */
    #[Test]
    public function no_console_surface_is_declared_public(): void
    {
        $public = [];

        foreach ($this->routes as $route) {
            $class = (string) ($route['class'] ?? '');
            if ($class === '' || !class_exists($class) || !is_subclass_of($class, OsSurfacePayloadInterface::class)) {
                continue;
            }

            $access = $route['accessType'] ?? null;
            $name = $access instanceof \BackedEnum ? (string) $access->value : (string) $access;

            if ($name === 'public') {
                $public[] = (string) ($route['path'] ?? '?') . '  [' . $class . ']';
            }
        }

        sort($public);

        self::assertSame([], $public, "Console surfaces declared public:\n  - " . implode("\n  - ", $public));
    }

    /**
     * A floor under the two tests above: if discovery returns nothing, both pass
     * vacuously and the gate looks covered when it was never examined.
     */
    #[Test]
    public function the_console_surface_is_not_empty(): void
    {
        $surfaces = 0;
        foreach ($this->routes as $route) {
            $class = (string) ($route['class'] ?? '');
            if ($class !== '' && class_exists($class) && is_subclass_of($class, OsSurfacePayloadInterface::class)) {
                $surfaces++;
            }
        }

        self::assertGreaterThan(10, $surfaces, 'Route discovery found almost no console surfaces; the checks above would pass vacuously.');
    }
}
