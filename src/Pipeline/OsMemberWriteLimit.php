<?php

declare(strict_types=1);

namespace Semitexa\Os\Pipeline;

use Semitexa\Core\Attribute\AsPipelineListener;
use Semitexa\Core\Attribute\InjectAsMutable;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Pipeline\AuthCheck;
use Semitexa\Core\Pipeline\PipelineListenerInterface;
use Semitexa\Core\Pipeline\RequestPipelineContext;
use Semitexa\Core\RateLimit\RateLimiter;
use Semitexa\Os\Application\Service\OsAuthPolicy;
use Semitexa\Os\Domain\Contract\OsSurfacePayloadInterface;
use Semitexa\Platform\User\Auth\UserPrincipal;

/**
 * A default rate for a member's writes to the console: a member is anyone the
 * site lets sign in, so one account must not be able to write without end.
 * `SEMITEXA_OS_MEMBER_WRITES_PER_MINUTE` (60 by default, 0 off) per account;
 * over it the answer is 429 with Retry-After and the handler does not run.
 *
 * After the gate (priority 5): a request the gate refuses is not counted.
 * Reads, the site's staff, and a live region's re-run are not counted.
 */
#[AsPipelineListener(phase: AuthCheck::class, priority: 6)]
final class OsMemberWriteLimit implements PipelineListenerInterface
{
    private const READS = ['GET', 'HEAD', 'OPTIONS'];

    #[InjectAsReadonly]
    protected OsAuthPolicy $policy;

    /** Execution-scoped: it reads the request it counts. */
    #[InjectAsMutable]
    protected RateLimiter $limiter;

    public function handle(RequestPipelineContext $context): void
    {
        if ($context->reRun || !$context->requestDto instanceof OsSurfacePayloadInterface) {
            return;
        }
        if (!isset($this->policy, $this->limiter) || !$this->policy->isRequired()) {
            return;
        }
        if (in_array(strtoupper($context->request->getMethod()), self::READS, true)) {
            return;
        }
        $principal = $context->authResult?->user;
        if (!$principal instanceof UserPrincipal || $principal->user->getRole()->isStaff()) {
            return;
        }
        $limit = $this->policy->memberWritesPerMinute();
        if ($limit === 0) {
            return;
        }

        $this->limiter->enforce('os-member-writes', $limit, 60, 'account:' . $principal->user->getId());
    }
}
