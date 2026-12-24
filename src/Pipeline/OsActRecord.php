<?php

declare(strict_types=1);

namespace Semitexa\Os\Pipeline;

use Semitexa\Auth\Context\AuthContextStore;
use Semitexa\Core\Attribute\AsPipelineListener;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Exception\AccessDeniedException;
use Semitexa\Core\Log\StaticLoggerBridge;
use Semitexa\Core\Pipeline\AuthCheck;
use Semitexa\Core\Pipeline\PipelineListenerInterface;
use Semitexa\Core\Pipeline\RequestPipelineContext;
use Semitexa\Core\Request;
use Semitexa\Os\Application\Payload\Request\ActLeavePayload;
use Semitexa\Os\Application\Service\OsWords;
use Semitexa\Platform\User\Application\Service\ActingAsUser;
use Semitexa\Platform\User\Auth\UserPrincipal;
use Semitexa\Ssr\Application\Payload\Request\HugEventPayload;
use Semitexa\Ssr\Application\Service\UiEvent\SignedContext;

/**
 * While an owner acts as a user, every request that is not a read goes on the act's record before
 * its handler runs, whichever route it is; one that cannot be recorded is refused. Last of the
 * phase, so what another gate refuses is not recorded as done.
 */
#[AsPipelineListener(phase: AuthCheck::class, priority: self::PRIORITY)]
final class OsActRecord implements PipelineListenerInterface
{
    /** After the gates, and after the signed context is bound to the request ({@see OsMemberWriteLimit::PRIORITY}). */
    public const PRIORITY = 1000;

    private const READS = ['GET', 'HEAD', 'OPTIONS'];

    #[InjectAsReadonly]
    protected ActingAsUser $acts;

    public function handle(RequestPipelineContext $context): void
    {
        $method = strtoupper($context->request->getMethod());
        if ($context->reRun || in_array($method, self::READS, true) || $context->requestDto instanceof ActLeavePayload) {
            return;
        }
        $principal = $context->authResult->user ?? AuthContextStore::getUser();
        if (!$principal instanceof UserPrincipal || $principal->act === null) {
            return;
        }
        $what = $context->requestDto instanceof HugEventPayload ? self::event($context->request) : '';
        try {
            $this->acts->record($principal->act->id, trim($method . ' ' . $context->request->getPath() . ' ' . $what), new \DateTimeImmutable());
        } catch (\Throwable $e) {
            StaticLoggerBridge::error('os', 'A request made while acting as a user could not be recorded and was refused.', ['act' => $principal->act->id, 'error' => $e->getMessage()]);

            throw new AccessDeniedException(OsWords::ofConsole()->say('os.refused.not-recorded'));
        }
    }

    /** What a page event does, from the context the server signed: the path is the same for every one. */
    private static function event(Request $request): string
    {
        $blob = $request->getJsonBody()['signedContext'] ?? null;
        $claims = is_string($blob) && $blob !== '' ? SignedContext::verify($blob) : null;
        $config = is_array($claims['cfg'] ?? null) ? $claims['cfg'] : []; // 'a': the action a form submits to
        $words = [$claims['c'] ?? null, $claims['p'] ?? null, $claims['e'] ?? null, $config['a'] ?? null];

        return implode(' ', array_filter($words, static fn (mixed $w): bool => is_string($w) && $w !== ''));
    }
}
