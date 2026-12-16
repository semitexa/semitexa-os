<?php

declare(strict_types=1);

namespace Semitexa\Os\Pipeline;

use Semitexa\Auth\Context\AuthContextStore;
use Semitexa\Core\Attribute\AsPipelineListener;
use Semitexa\Core\Attribute\InjectAsMutable;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Pipeline\AuthCheck;
use Semitexa\Core\Pipeline\PipelineListenerInterface;
use Semitexa\Core\Pipeline\RequestPipelineContext;
use Semitexa\Core\RateLimit\RateLimiter;
use Semitexa\Core\Request;
use Semitexa\Os\Application\Service\OsAuthPolicy;
use Semitexa\Os\Domain\Contract\OsSurfacePayloadInterface;
use Semitexa\PlatformUi\Application\Component\Builtin\CollaborativeFormComponent;
use Semitexa\PlatformUi\Application\Component\Builtin\FormComponent;
use Semitexa\PlatformUi\Application\Component\Builtin\GridComponent;
use Semitexa\PlatformUi\Application\Service\Component\UiComponentRegistry;
use Semitexa\Platform\User\Auth\UserPrincipal;
use Semitexa\Ssr\Application\Payload\Request\HugEventPayload;
use Semitexa\Ssr\Application\Service\UiEvent\SignedContext;

/**
 * A default rate for a member's writes to the console: a member is anyone the
 * site lets sign in, so one account must not be able to write without end.
 * `SEMITEXA_OS_MEMBER_WRITES_PER_MINUTE` (60 by default, 0 off) per account;
 * over it the answer is 429 with Retry-After and the handler does not run.
 *
 * After the gate (priority 5): a request the gate refuses is not counted.
 * Reads, the site's staff, and a live region's re-run are not counted.
 *
 * An app window writes through the UI event endpoint too, whose payload is no
 * console surface: those requests count when their SIGNED context names a
 * write ({@see self::WRITES}: a form's submit, a collaborative form's save, a
 * grid's row or bulk action). What the client says about the event
 * (semanticEvent) is never trusted, a context that fails verification is not
 * counted (the endpoint refuses it anyway), and a grid sort, a draft keystroke
 * or a component redraw is not a write (Fable, bug-os-member-hug-form-writes-skip-write-limit).
 *
 * The budget is the account's, not the console's: the same signed form posted
 * from any page of the site counts, so the limit cannot be stepped around by
 * submitting the console's form elsewhere (CodeRabbit, os#54).
 *
 * After the signed-context binding too ({@see self::PRIORITY}): a context the
 * page minted carries its session and tenant, and verifies only once the
 * request's binding is set.
 */
#[AsPipelineListener(phase: AuthCheck::class, priority: self::PRIORITY)]
final class OsMemberWriteLimit implements PipelineListenerInterface
{
    /** Above BindRequestToComponentRendererListener (100), which binds the signed context to the request. */
    public const PRIORITY = 101;

    private const READS = ['GET', 'HEAD', 'OPTIONS'];

    /** Component class => the signed "part/event" pairs that write. */
    private const WRITES = [
        FormComponent::class => ['form/submit'],
        CollaborativeFormComponent::class => ['form/save'],
        GridComponent::class => ['action/invoke'],
    ];

    #[InjectAsReadonly]
    protected OsAuthPolicy $policy;

    /** Execution-scoped: it reads the request it counts. */
    #[InjectAsMutable]
    protected RateLimiter $limiter;

    public function handle(RequestPipelineContext $context): void
    {
        if ($context->reRun) {
            return;
        }
        $counted = $context->requestDto instanceof OsSurfacePayloadInterface
            || ($context->requestDto instanceof HugEventPayload && self::isSignedWrite($context->request));
        if (!$counted) {
            return;
        }
        if (!isset($this->policy, $this->limiter) || !$this->policy->isRequired()) {
            return;
        }
        if (in_array(strtoupper($context->request->getMethod()), self::READS, true)) {
            return;
        }
        $principal = $context->authResult->user ?? AuthContextStore::getUser();
        if (!$principal instanceof UserPrincipal || $principal->user->getRole()->isStaff()) {
            return;
        }
        $limit = $this->policy->memberWritesPerMinute();
        if ($limit === 0) {
            return;
        }

        $this->limiter->enforce('os-member-writes', $limit, 60, 'account:' . $principal->user->getId());
    }

    /** The body's signed context verifies and names one of the {@see self::WRITES}. */
    private static function isSignedWrite(Request $request): bool
    {
        $blob = $request->getJsonBody()['signedContext'] ?? null;
        $claims = is_string($blob) && $blob !== '' ? SignedContext::verify($blob) : null;
        $component = $claims['c'] ?? null;
        $part = $claims['p'] ?? null;
        $event = $claims['e'] ?? null;
        if (!is_string($component) || !is_string($part) || !is_string($event)) {
            return false;
        }
        $metadata = UiComponentRegistry::get($component);
        if ($metadata === null) {
            return false;
        }
        foreach (self::WRITES as $class => $writes) {
            if (is_a($metadata->class, $class, true) && in_array($part . '/' . $event, $writes, true)) {
                return true;
            }
        }

        return false;
    }
}
