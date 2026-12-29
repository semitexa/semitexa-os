<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Service;

use Semitexa\Core\Attribute\AsService;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Core\Log\FallbackErrorLogger;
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
 *
 * @phpstan-import-type Shown from ModelConnectionsView
 * @phpstan-import-type OfSettings from ModelConnectionsView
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
            return $this->notTheirs($resource, $words);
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
            if ($user === null) {
                StaticLoggerBridge::info('os', 'A connection to a model provider was changed at a console without a sign-in.', $what);
            } elseif (!$this->journal->record($user->getId(), $user->getTenantId(), SecurityEventKind::ModelConnection, OsClientLabel::of($userAgent), $now, $what)) {
                // It is done already, and a journal that cannot be written stops nothing: the log says then who did what.
                FallbackErrorLogger::log('A connection to a model provider was changed, and the journal could not be written', ['account' => $user->getId()] + $what);
            }
        }

        return OsJsonAnswer::of($resource, 200, ['ok' => true, 'said' => $words->say($said, ['name' => $connection->getName()])] + $this->listed($words));
    }

    /**
     * The models of a provider, for a person to choose from. Nothing is changed by the question, so no journal says it.
     *
     * @param \Closure(): (list<array{name: string, title: string}>|null) $ask
     */
    public function models(ResourceResponse $resource, ?SessionInterface $session, \Closure $ask): ResourceResponse
    {
        $words = OsWords::ofConsole();
        if (!$this->mayBeMadeBy($session)) {
            return $this->notTheirs($resource, $words);
        }
        try {
            return OsJsonAnswer::of($resource, 200, ['ok' => true, 'models' => $ask()]);
        } catch (ModelConnectionRefusedException $e) {
            return $this->refused($resource, $e, $words);
        }
    }

    private function notTheirs(ResourceResponse $resource, OsWords $words): ResourceResponse
    {
        return OsJsonAnswer::of($resource, 403, ['error' => $words->say('os.providers.refused.not-the-owner')]);
    }

    private function refused(ResourceResponse $resource, ModelConnectionRefusedException $e, OsWords $words): ResourceResponse
    {
        $why = $words->say('os.providers.refused.' . $e->refusal->value, $e->params);
        $field = $e->refusal->field();
        $body = ['error' => $why] + ($field === '' ? [] : ['errors' => [$field => [$why]]]);
        [$status, $isStale] = match ($e->refusal) {
            ModelConnectionRefusal::Gone => [404, true],
            ModelConnectionRefusal::ChangedMeanwhile => [409, true],
            // The app secret has changed since the window was opened, which shows a key that can be kept.
            ModelConnectionRefusal::KeyDoesNotOpen => [422, true],
            default => [422, false],
        };

        // Where what the window shows is not what there is any more, the answer brings what there is.
        return OsJsonAnswer::of($resource, $status, $body + ($isStale ? $this->listed($words) : []));
    }

    /** @return array{connections: list<Shown>, settings: list<OfSettings>} what the window lists */
    private function listed(OsWords $words): array
    {
        return ['connections' => $this->view->connections($words), 'settings' => $this->view->ofSettings($words)];
    }
}
