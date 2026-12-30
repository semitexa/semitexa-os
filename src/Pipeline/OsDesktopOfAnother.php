<?php

declare(strict_types=1);

namespace Semitexa\Os\Pipeline;

use Semitexa\Core\Attribute\AsPipelineListener;
use Semitexa\Core\Pipeline\AuthCheck;
use Semitexa\Core\Pipeline\Exception\AuthenticationRequiredException;
use Semitexa\Core\Pipeline\PipelineListenerInterface;
use Semitexa\Core\Pipeline\RequestPipelineContext;
use Semitexa\Os\Application\Service\OsPersonalSetting;
use Semitexa\Os\Application\Service\OsWords;
use Semitexa\Os\Domain\Contract\OsSurfacePayloadInterface;

/**
 * A desktop left open in another tab. The tabs of a browser share one session: when somebody signs out in one of
 * them and the next person signs in, what is pressed on the desktop of the first would go as the second.
 *
 * The desktop names the account it was drawn for with all it sends (js/shell.js). A request of another account's
 * desktop is answered as one that nobody is signed in for, 401, and the desktop loads itself again. It guards
 * against a mix-up, not against a person: whoever leaves the header out is judged by {@see OsAdminGate} as before.
 *
 * After AuthorizationListener (0), which says who is signed in, and before the gate (5).
 */
#[AsPipelineListener(phase: AuthCheck::class, priority: 4)]
final class OsDesktopOfAnother implements PipelineListenerInterface
{
    public const string HEADER = 'X-OS-Account';

    public function handle(RequestPipelineContext $context): void
    {
        if (!$context->requestDto instanceof OsSurfacePayloadInterface) {
            return;
        }
        $drawnFor = $context->request->getHeader(self::HEADER) ?? '';
        if ($drawnFor !== '' && !hash_equals(OsPersonalSetting::mark(OsPersonalSetting::DESKTOP), $drawnFor)) {
            throw new AuthenticationRequiredException(OsWords::ofVisitor()->say('os.refused.sign-in'));
        }
    }
}
