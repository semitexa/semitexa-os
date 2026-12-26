<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Service;

use Semitexa\Core\Attribute\AsService;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Core\Log\StaticLoggerBridge;
use Semitexa\Core\Session\SessionInterface;
use Semitexa\Os\Application\Handler\PayloadHandler\OsJsonAnswer;
use Semitexa\Os\Domain\Enum\ModelConnectionRefusal;
use Semitexa\Os\Domain\Exception\ModelConnectionRefusedException;
use Semitexa\Os\Domain\Model\ModelConnection;
use Semitexa\Platform\User\Application\Service\SecurityJournal;
use Semitexa\Platform\User\Domain\Enum\SecurityEventKind;

/**
 * A request of the AI providers window: whether it may be made, what is answered, and what the journal of whoever made
 * it says. The gate lets only the server's owner through to these routes; it is asked here once more, as a provider is
 * sent the platform's key on the word of such a request.
 */
#[AsService]
final class ModelConnectionRequests
{
    public const string CHECKED = 'checked';

    #[InjectAsReadonly]
    protected OsSkillScope $scope;

    #[InjectAsReadonly]
    protected OsAdminSession $admins;

    #[InjectAsReadonly]
    protected ModelConnectionsView $view;

    #[InjectAsReadonly]
    protected SecurityJournal $journal;

    /** Whether the platform's connections are this person's to see and change. */
    public function mayBeMadeBy(?SessionInterface $session): bool
    {
        return $this->scope->forSession($session)?->unrestricted === true;
    }

    /**
     * @param \Closure(string, \DateTimeImmutable): array{ModelConnection, string} $do is given the account that asks ('' = none) and the time; returns the connection and what was done with it
     */
    public function answer(ResourceResponse $resource, ?SessionInterface $session, ?string $userAgent, \Closure $do): ResourceResponse
    {
        $words = OsWords::ofConsole();
        if (!$this->mayBeMadeBy($session)) {
            return OsJsonAnswer::of($resource, 403, ['error' => $words->say('os.providers.refused.not-the-owner')]);
        }
        $user = $this->admins->currentPrincipal($session)?->user;
        $now = new \DateTimeImmutable();
        try {
            [$connection, $did] = $do($user?->getId() ?? '', $now);
        } catch (ModelConnectionRefusedException $e) {
            return $this->refused($resource, $e, $words);
        }

        $said = 'os.providers.did.' . $did . ($did === self::CHECKED && !$connection->hasKey() ? '-without-key' : '');
        if ($did !== self::CHECKED) {
            $what = ['did' => $did, 'name' => $connection->getName(), 'provider' => $connection->getProvider()];
            if ($user !== null) {
                $this->journal->record($user->getId(), $user->getTenantId(), SecurityEventKind::ModelConnection, OsClientLabel::of($userAgent), $now, $what);
            } else {
                StaticLoggerBridge::info('os', 'A connection to a model provider was changed at a console without a sign-in.', $what);
            }
        }

        return OsJsonAnswer::of($resource, 200, ['ok' => true, 'said' => $words->say($said, ['name' => $connection->getName()]), 'connections' => $this->view->connections($words)]);
    }

    private function refused(ResourceResponse $resource, ModelConnectionRefusedException $e, OsWords $words): ResourceResponse
    {
        $why = $words->say('os.providers.refused.' . $e->refusal->value, $e->params);
        $field = $e->refusal->field();

        return match ($e->refusal) {
            // What the window shows is not what there is any more.
            ModelConnectionRefusal::Gone => OsJsonAnswer::of($resource, 404, ['error' => $why, 'connections' => $this->view->connections($words)]),
            ModelConnectionRefusal::ChangedMeanwhile => OsJsonAnswer::of($resource, 409, ['error' => $why, 'connections' => $this->view->connections($words)]),
            default => OsJsonAnswer::of($resource, 422, $field === '' ? ['error' => $why] : ['error' => $why, 'errors' => [$field => [$why]]]),
        };
    }
}
