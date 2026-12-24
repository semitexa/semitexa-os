<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Handler\PayloadHandler;

use Semitexa\Core\Attribute\AsPayloadHandler;
use Semitexa\Core\Attribute\InjectAsMutable;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Contract\TypedHandlerInterface;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Core\Log\FallbackErrorLogger;
use Semitexa\Core\Request;
use Semitexa\Core\Session\SessionInterface;
use Semitexa\Orm\Exception\StaleAggregateException;
use Semitexa\Orm\OrmManager;
use Semitexa\Os\Application\Payload\Request\PasswordChangePayload;
use Semitexa\Os\Application\Service\OsAdminSession;
use Semitexa\Os\Application\Service\OsClientLabel;
use Semitexa\Os\Application\Service\OsWords;
use Semitexa\Platform\User\Application\Service\PasswordHasher;
use Semitexa\Platform\User\Application\Service\SecurityJournal;
use Semitexa\Platform\User\Application\Service\SignInRegistry;
use Semitexa\Platform\User\Domain\Enum\SecurityEventKind;
use Semitexa\Platform\User\Domain\Contract\PlatformUserRepositoryInterface;

/**
 * Sets the signed-in person's own password.
 *
 * Changing a password used to mean asking an operator to run a CLI command,
 * which makes the operator a keylogger by protocol: the only way to get a new
 * password was for someone else to choose it and tell you.
 *
 * `user:password` stays as the operator's path — it is also the way out of a
 * lockout, and someone locked out cannot reach this route by definition.
 *
 * The current password is verified here even though the caller is already
 * signed in. A session is a bearer token; without this check a borrowed one
 * could lock the owner out of their own account.
 */
#[AsPayloadHandler(payload: PasswordChangePayload::class, resource: ResourceResponse::class)]
final class PasswordChangeHandler implements TypedHandlerInterface
{
    #[InjectAsMutable]
    protected SessionInterface $session;

    #[InjectAsReadonly]
    protected OsAdminSession $admins;

    #[InjectAsReadonly]
    protected PlatformUserRepositoryInterface $users;

    #[InjectAsReadonly]
    protected PasswordHasher $hasher;

    /** Unset where the handler is built by hand (tests): the write runs alone, no session is kept or ended. */
    #[InjectAsReadonly]
    protected OrmManager $orm;

    /** Unset where built by hand: see $orm. */
    #[InjectAsReadonly]
    protected SignInRegistry $signIns;

    /** Unset where built by hand: the change is not journaled then. */
    #[InjectAsReadonly]
    protected SecurityJournal $journal;

    /** Read for the journal's coarse client name; unset where built by hand. */
    #[InjectAsMutable]
    protected Request $request;

    public function handle(PasswordChangePayload $payload, ResourceResponse $resource): ResourceResponse
    {
        $principal = $this->admins->currentPrincipal(isset($this->session) ? $this->session : null);
        $user = $principal?->user;
        $words = OsWords::ofConsole();

        if ($user === null) {
            return $this->json($resource, 401, ['error' => $words->say('os.settings.refused.sign-in')]);
        }
        if ($principal->isActedAs()) {
            return $this->json($resource, 403, ['error' => $words->say('os.settings.refused.password-is-theirs')]);
        }

        if (!$user->verifyPassword($payload->getCurrentPassword())) {
            // Deliberately the same shape as any other refusal, and deliberately
            // not "that is not your password" — this route is reachable only by
            // someone already holding the session, so the useful signal is that
            // it did not work, not which half was wrong.
            return $this->json($resource, 422, ['errors' => ['currentPassword' => [$words->say('os.settings.refused.current-password')]]]);
        }

        $new = $payload->getNewPassword();

        if ($user->verifyPassword($new)) {
            return $this->json($resource, 422, [
                'errors' => ['newPassword' => [$words->say('os.settings.refused.same-password')]],
            ]);
        }

        try {
            $hash = $this->hasher->hash($new);
        } catch (\InvalidArgumentException $e) {
            // The hasher owns the policy, and only it refuses. What it refuses today is said in the
            // console's language; a rule it gets later is told in its own words until it has some here.
            $why = match (true) {
                trim($new) === '' => $words->say('os.settings.refused.enter-new-password'),
                mb_strlen($new) < PasswordHasher::MIN_LENGTH => $words->say('os.settings.refused.short-password', ['min' => PasswordHasher::MIN_LENGTH]),
                default => $e->getMessage(),
            };

            return $this->json($resource, 422, ['errors' => ['newPassword' => [$why]]]);
        }

        $changed = $user->withPasswordHash($hash);
        $handle = $this->admins->signInHandle($this->session);
        $now = new \DateTimeImmutable();
        try {
            // The write and this session's move to the new password in one transaction: a stale
            // write (StaleAggregateException) rolls back the move too, so no session is ended or
            // re-versioned for a password that was never set (SignInRegistry::keepOnly()).
            $kept = $this->inOneTransaction(function () use ($changed, $user, $handle, $now): bool {
                $this->users->update($changed);

                return $handle !== null && isset($this->signIns)
                    && $this->signIns->keepOnly($handle, $changed, $user->getCredentialVersion(), SignInRegistry::ENDED_PASSWORD, $now);
            });
        } catch (StaleAggregateException) {
            // A sign-in elsewhere wrote the account between the read and this
            // write (row_version): nothing changed, and saying so beats a 500.
            return $this->json($resource, 409, ['error' => $words->say('os.settings.refused.account-changed')]);
        }

        // A password change is exactly the moment someone acts on a suspicion
        // that an old session is not theirs alone. The new password ends every
        // other session (keepOnly() marks them ended); this one goes on with it,
        // on a rotated id, under its own row when that was kept.
        $client = OsClientLabel::of(isset($this->request) ? $this->request->getHeader('User-Agent') : null);

        // Journaled as soon as it is committed, before anything below can fail. The journal
        // swallows its own outage: the password is changed either way.
        if (isset($this->journal)) {
            $this->journal->record($changed->getId(), $changed->getTenantId(), SecurityEventKind::PasswordChanged, $client, $now);
        }

        try {
            $this->admins->signIn($this->session, $changed, $client, $kept ? $handle : null);
        } catch (\Throwable $e) {
            // The password is committed, but this session could not be carried over to it (its
            // row was ended meanwhile and a new one could not be written): say it changed, and
            // that it takes a sign-in with the new one (review, os#59).
            FallbackErrorLogger::log('A changed password could not keep its session', ['user' => $changed->getId(), 'error' => $e->getMessage()]);

            return $this->json($resource, 200, ['ok' => true, 'signInAgain' => true]);
        }

        return $this->json($resource, 200, ['ok' => true]);
    }

    /**
     * @param callable(): bool $work
     */
    private function inOneTransaction(callable $work): bool
    {
        return isset($this->orm) ? (bool) $this->orm->getTransactionManager()->run($work) : $work();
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
