<?php

declare(strict_types=1);

namespace Semitexa\Os\Tests\Unit\Auth;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Authorization\Attribute\AsProtectedPayload;
use Semitexa\Core\Attribute\AsPublicPayload;
use Semitexa\Crud\Attribute\AsProtectedFeed;
use Semitexa\Os\Domain\Contract\OsContentSurfaceInterface;
use Semitexa\Os\Domain\Contract\OsOperatorSurfaceInterface;
use Semitexa\Os\Domain\Contract\OsMemberSurfaceInterface;
use Semitexa\Os\Domain\Contract\OsStaffSurfaceInterface;
use Semitexa\Os\Domain\Contract\OsSurfacePayloadInterface;

/**
 * Static pins for the shape of the gate.
 *
 * The console's routes were all public once. A new payload copied from an old
 * one inherits that, and nothing at runtime would complain: the route would
 * simply answer anonymous callers, which for /os/intent means running the
 * site's own skills for a stranger. These tests are the thing that complains.
 */
final class OsGuardedSurfaceTest extends TestCase
{
    private const PAYLOAD_DIR = __DIR__ . '/../../../src/Application/Payload/Request';

    /**
     * The door itself, and the page that points at it. Everything else in the
     * console is gated.
     */
    private const PUBLIC_BY_DESIGN = [
        // An application's request arrives before the person has signed in; it only waits for them.
        'AgentAskPayload.php',
        // An owner's one-time link to a user's site, where they are nobody yet, and the way back.
        'ActEnterPayload.php',
        'ActLeavePayload.php',
        // Signing in through a provider: whoever comes has no session yet, and the page that asks shows only what waits in this browser.
        'OsConnectPayload.php',
        'OsConnectSubmitPayload.php',
        'OsExternalSignInCallbackPayload.php',
        'OsExternalSignInPayload.php',
        'OsLoginPayload.php',
        'OsLoginSubmitPayload.php',
        'OsLogoutPayload.php',
        'OsShellPayload.php',
        // Self-registration, for a visitor without an account; 404 until the site opens it.
        'OsSignUpConfirmPayload.php',
        'OsSignUpConfirmSubmitPayload.php',
        'OsSignUpPayload.php',
        'OsSignUpSubmitPayload.php',
    ];

    #[Test]
    public function every_console_route_except_the_door_is_protected_and_marked(): void
    {
        $public = [];
        $unmarked = [];

        foreach (self::payloadFiles() as $file => $source) {
            if (in_array($file, self::PUBLIC_BY_DESIGN, true)) {
                continue;
            }

            // A grid's rows are a route too: #[AsProtectedFeed] is the same gate under a feed's name.
            // verify:accept-test-change a second protected attribute is recognised; a route with neither still fails
            if (!str_contains($source, '#[' . self::shortName(AsProtectedPayload::class) . '(')
                && !str_contains($source, '#[' . self::shortName(AsProtectedFeed::class) . '(')
            ) {
                $public[] = $file;
            }

            // Any marker counts: OsContentSurfaceInterface and
            // OsOperatorSurfaceInterface extend the base one, so a payload
            // carrying either is just as visible to OsAdminGate — it has
            // additionally said which audience it belongs to. Checking only the
            // base name would read every such surface as unmarked.
            $marked = str_contains($source, self::shortName(OsSurfacePayloadInterface::class))
                || str_contains($source, self::shortName(OsContentSurfaceInterface::class))
                || str_contains($source, self::shortName(OsOperatorSurfaceInterface::class))
                || str_contains($source, self::shortName(OsStaffSurfaceInterface::class))
                || str_contains($source, self::shortName(OsMemberSurfaceInterface::class));

            if (!$marked) {
                $unmarked[] = $file;
            }
        }

        self::assertSame([], $public, 'These console routes still answer anonymous callers: ' . implode(', ', $public));
        self::assertSame([], $unmarked, 'These routes are protected but invisible to OsAdminGate, so a signed-in site customer passes: ' . implode(', ', $unmarked));
    }

    #[Test]
    public function the_content_marker_is_still_a_console_marker(): void
    {
        // The check above accepts either name because one extends the other. If
        // that ever stopped being true, every content surface would silently
        // fall out of OsAdminGate's reach and answer any signed-in site
        // customer — the exact hole this suite exists to keep closed.
        self::assertTrue(is_a(OsContentSurfaceInterface::class, OsSurfacePayloadInterface::class, true));
        self::assertTrue(is_a(OsOperatorSurfaceInterface::class, OsSurfacePayloadInterface::class, true));
        foreach ([OsStaffSurfaceInterface::class, OsMemberSurfaceInterface::class] as $marker) {
            self::assertContains(OsSurfacePayloadInterface::class, class_implements($marker) ?: [], $marker);
        }
    }

    #[Test]
    public function the_sign_in_routes_stay_reachable_without_a_session(): void
    {
        foreach (self::PUBLIC_BY_DESIGN as $file) {
            $source = file_get_contents(self::PAYLOAD_DIR . '/' . $file);
            self::assertIsString($source);
            self::assertStringContainsString(
                '#[' . self::shortName(AsPublicPayload::class) . '(',
                $source,
                $file . ' must stay public — gating the door locks everyone out permanently.',
            );
        }
    }

    #[Test]
    public function the_shell_javascript_sends_the_csrf_token_it_now_needs(): void
    {
        // Once the routes are authenticated, CsrfListener starts enforcing on
        // every POST from the shell. Without the header the console answers 403
        // to its own UI, which looks like the feature is broken rather than
        // protected.
        $shell = file_get_contents(__DIR__ . '/../../../src/Application/Static/js/shell.js');
        self::assertIsString($shell);

        // verify:accept-test-change the shell no longer keeps its own copy of the cookie rule; it asks Platform UI's client core (readCsrfToken reads XSRF-TOKEN), so the literal moved there
        self::assertStringContainsString('core.readCsrfToken()', $shell);
        self::assertStringContainsString("headers['X-CSRF-Token']", $shell);
        self::assertStringContainsString('res.status === 401', $shell);
    }

    /** @return iterable<string, string> */
    private static function payloadFiles(): iterable
    {
        foreach (glob(self::PAYLOAD_DIR . '/*.php') ?: [] as $path) {
            $source = file_get_contents($path);
            if (is_string($source)) {
                yield basename($path) => $source;
            }
        }
    }

    private static function shortName(string $fqcn): string
    {
        $parts = explode('\\', $fqcn);

        return end($parts);
    }
}
