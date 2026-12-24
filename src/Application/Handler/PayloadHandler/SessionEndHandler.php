<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Handler\PayloadHandler;

use Semitexa\Core\Attribute\AsPayloadHandler;
use Semitexa\Core\Attribute\InjectAsMutable;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Contract\TypedHandlerInterface;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Core\Request;
use Semitexa\Core\Session\SessionInterface;
use Semitexa\Os\Application\Payload\Request\SessionEndPayload;
use Semitexa\Os\Application\Service\OsAdminSession;
use Semitexa\Os\Application\Service\OsClientLabel;
use Semitexa\Os\Application\Service\OsWords;
use Semitexa\Platform\User\Application\Service\SecurityJournal;
use Semitexa\Platform\User\Application\Service\SignInRegistry;
use Semitexa\Platform\User\Domain\Enum\SecurityEventKind;

/**
 * Ends a session of the signed-in account from its Settings: one by its listed id, or all but
 * this one. The ended session is refused at its next request (OsAdminSession::current()).
 */
#[AsPayloadHandler(payload: SessionEndPayload::class, resource: ResourceResponse::class)]
final class SessionEndHandler implements TypedHandlerInterface
{
    #[InjectAsMutable]
    protected SessionInterface $session;

    #[InjectAsReadonly]
    protected OsAdminSession $admins;

    #[InjectAsReadonly]
    protected SignInRegistry $signIns;

    /** Unset where the handler is built by hand (tests): nothing is journaled then. */
    #[InjectAsReadonly]
    protected SecurityJournal $journal;

    /** Read for the journal's coarse client name; unset where built by hand. */
    #[InjectAsMutable]
    protected Request $request;

    public function handle(SessionEndPayload $payload, ResourceResponse $resource): ResourceResponse
    {
        $session = isset($this->session) ? $this->session : null;
        $principal = $this->admins->currentPrincipal($session);
        $user = $principal?->user;
        if ($user === null) {
            return $this->json($resource, 401, ['error' => OsWords::ofConsole()->say('os.settings.refused.sign-in')]);
        }
        if ($principal->isActedAs()) {
            return $this->json($resource, 403, ['error' => OsWords::ofConsole()->say('os.settings.refused.sessions-are-theirs')]);
        }
        // As Settings shows it: the password form only (review, os#60).
        if ($user->isPasswordIssuedByOperator()) {
            return $this->json($resource, 403, ['error' => OsWords::ofConsole()->say('os.settings.refused.own-password-first')]);
        }

        $now = new \DateTimeImmutable();
        $ended = $payload->isOthers()
            ? $this->signIns->endOthers($user->getId(), (string) $this->admins->signInHandle($session), SignInRegistry::ENDED_BY_ACCOUNT, $now)
            : (int) $this->signIns->end($user->getId(), $payload->getId(), SignInRegistry::ENDED_BY_ACCOUNT, $now);

        if (!$payload->isOthers() && $ended === 0) {
            return $this->json($resource, 404, ['error' => OsWords::ofConsole()->say('os.settings.refused.session-over')]);
        }

        // Best effort, as every journal write is: a journal outage never blocks a security act
        // (design, account-security), and the registry row's ended_at/ended_reason remain the
        // record the ending happened.
        if ($ended > 0 && isset($this->journal)) {
            $client = OsClientLabel::of(isset($this->request) ? $this->request->getHeader('User-Agent') : null);
            $this->journal->record($user->getId(), $user->getTenantId(), SecurityEventKind::SessionEnded, $client, $now, ['sessions_ended' => $ended]);
        }

        return $this->json($resource, 200, ['ok' => true, 'ended' => $ended]);
    }

    /** @param array<string, mixed> $body */
    private function json(ResourceResponse $resource, int $status, array $body): ResourceResponse
    {
        return $resource
            ->setStatusCode($status)
            ->setContent((string) json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))
            ->setHeader('Content-Type', 'application/json');
    }
}
