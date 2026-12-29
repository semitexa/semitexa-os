<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Handler\PayloadHandler;

use Semitexa\Api\Domain\Model\MachineCredential;
use Semitexa\Auth\Context\AuthContextStore;
use Semitexa\Core\Attribute\AsPayloadHandler;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Contract\TypedHandlerInterface;
use Semitexa\Core\Log\FallbackErrorLogger;
use Semitexa\Os\Application\Payload\Request\UsersAppPayload;
use Semitexa\Os\Application\Resource\Response\UsersAppResource;
use Semitexa\Os\Application\Service\UsersExtensions;
use Semitexa\Os\Domain\Contract\Users\UserCardSectionInterface;
use Semitexa\Os\Application\Service\OsAccountAccess;
use Semitexa\Os\Application\Service\OsPersonalTokens;
use Semitexa\Os\Application\Service\OsWords;
use Semitexa\Platform\User\Application\Service\ActingAsUser;
use Semitexa\Platform\User\Application\Service\UserAdministration;
use Semitexa\Platform\User\Auth\UserPrincipal;
use Semitexa\Platform\User\Domain\Contract\PlatformUserRepositoryInterface;
use Semitexa\Platform\User\Domain\Model\PlatformUser;
use Semitexa\Platform\User\Domain\Model\UserAct;

/**
 * The Users window. Without a ref, the page is the grid (rows from UsersFeed).
 * With one, it is that user's card, for someone who may see them; anyone else
 * is told there is no such user (404), so ids of other sites are not confirmed.
 *
 * @phpstan-type Step array{at: string, action: string}
 * @phpstan-type Past array{line: string, done: list<Step>}
 * @phpstan-type Agent array{id: string, name: string, line: string, live: bool, revoke: string, done: list<Step>}
 * @phpstan-type Acts array{refusal: ?string, past: list<Past>, agents: list<Agent>, failed: bool}
 */
#[AsPayloadHandler(payload: UsersAppPayload::class, resource: UsersAppResource::class)]
final class UsersAppHandler implements TypedHandlerInterface
{
    #[InjectAsReadonly]
    protected PlatformUserRepositoryInterface $users;

    /** Unset where the handler is built by hand (tests): the card offers no signing in as the user then. */
    #[InjectAsReadonly]
    protected ActingAsUser $acts;

    /** Unset where built by hand: no agents on the card then. */
    #[InjectAsReadonly]
    protected OsPersonalTokens $tokens;

    public function handle(UsersAppPayload $payload, UsersAppResource $resource): UsersAppResource
    {
        $words = OsWords::ofConsole()->throughoutThePage();
        $visitor = AuthContextStore::getUser();
        $visitor = $visitor instanceof UserPrincipal ? $visitor : null;
        if ($payload->getRef() === '') {
            return $resource->asList($words, $visitor !== null);
        }

        $user = $this->users->findById($payload->getRef());
        if ($user === null || !UserAdministration::maySee($visitor, $user->getRole()->value, $user->getTenantId())) {
            $resource->setStatusCode(404);

            return $resource->asMissing($words, $payload->getRef());
        }

        $lastLogin = $user->getLastLoginAt();

        return $resource->asCard(
            $words,
            [
                'id' => $user->getId(),
                'email' => $user->getEmail(),
                'name' => $user->getDisplayName(),
                'role' => $user->getRole()->value,
                'status' => $user->getStatus()->value,
                'site' => $user->getTenantId(),
                'createdAt' => $words->when($user->getCreatedAt()),
                'lastLoginAt' => $lastLogin === null ? '' : $words->when($lastLogin),
                'self' => $visitor !== null && $visitor->getId() === $user->getId(),
            ],
            ['displayName' => $user->getDisplayName(), 'email' => $user->getEmail(), 'role' => $user->getRole()->value, 'status' => $user->getStatus()->value],
            UserAdministration::mayManage($visitor),
            $visitor === null ? [] : self::sections($user, $visitor, $words),
            $visitor === null ? [] : self::actions($user, $visitor),
        )->withActs($visitor?->isOwner() === true && !$user->isOwner() ? $this->acts($visitor->user, $user, $words) : null);
    }

    /**
     * For an owner: whether they may sign in as this user, and the times one did.
     *
     * @return Acts|null
     */
    private function acts(PlatformUser $owner, PlatformUser $user, OsWords $words): ?array
    {
        if (!isset($this->acts)) {
            return null;
        }
        $utc = new \DateTimeZone('UTC');
        $now = new \DateTimeImmutable();
        $who = fn (string $id): string => $id === $owner->getId() ? $words->say('os.users.you') : ($this->users->findById($id)?->getEmail() ?? $words->say('os.users.deleted-account'));
        $past = $agents = [];
        try {
            foreach ($this->acts->acts($user->getId(), 20, forAgents: false) as $act) {
                $past[] = [
                    'line' => $words->say($act->isOver($now) ? 'os.users.act-over' : 'os.users.act-now', [
                        'who' => $who($act->actorId), 'span' => $words->span($act->startedAt, $act->endedAt ?? $act->endsAt), 'reason' => $act->reason,
                    ]),
                    'done' => array_map(static fn (array $d): array => ['at' => $d['at']->setTimezone($utc)->format('H:i:s'), 'action' => $d['action']], $this->acts->done($act->id, 200)),
                ];
            }
            $over = 0;
            foreach (isset($this->tokens) ? $this->tokens->agents($user) : [] as ['act' => $act, 'token' => $token]) {
                // Every live one is there to be revoked; of those that ended, the latest.
                $live = !$act->isOver($now) && OsPersonalTokens::works($user, $token);
                if (!$live && ++$over > 20) {
                    continue;
                }
                $used = $token->getLastUsedAt();
                $agents[] = [
                    'id' => $token->getId(),
                    'name' => $token->getClientName(),
                    'line' => $words->say($live ? 'os.users.agent-works' : 'os.users.agent-ended', [
                        'who' => $who($act->actorId), 'until' => $words->when($live ? $act->endsAt : self::stopped($user, $act, $token)),
                        'used' => $used === null ? $words->say('os.users.never-used') : $words->say('os.users.last-used', ['at' => $words->when($used)]),
                    ]),
                    'live' => $live,
                    'revoke' => $words->say('os.users.revoke-of', ['agent' => $token->getClientName()]),
                    'done' => array_map(static fn (array $d): array => ['at' => $d['at']->setTimezone($utc)->format('Y-m-d H:i:s'), 'action' => $d['action']], $this->acts->done($act->id, 100, latest: true)),
                ];
            }
        } catch (\Throwable $e) {
            FallbackErrorLogger::log('A user card could not read who signed in as the user', ['error' => $e->getMessage()]);

            return ['refusal' => null, 'past' => [], 'agents' => [], 'failed' => true];
        }

        $refusal = ActingAsUser::whyNot($owner, $user);

        return ['refusal' => $refusal === null ? null : $words->why($refusal), 'past' => $past, 'agents' => $agents, 'failed' => false];
    }

    /** When an agent stopped: with its act, with its token, or with all the tokens of the account, whichever came first. */
    private static function stopped(PlatformUser $user, UserAct $act, MachineCredential $token): \DateTimeImmutable
    {
        return min(array_filter([
            $act->endedAt ?? $act->endsAt,
            $token->getRevokedAt(),
            OsAccountAccess::counts($user, $token->getCreatedAt()) ? null : $user->getTokensCountFrom(),
        ]));
    }

    /**
     * The modules' sections of this card: a section that throws is named
     * unavailable, and the rest of the card still renders.
     *
     * @return list<array{title: string, html: ?string, failed: bool}>
     */
    private static function sections(PlatformUser $user, UserPrincipal $visitor, OsWords $words): array
    {
        $out = [];
        foreach (UsersExtensions::sections() as $section) {
            try {
                $html = $section->render($user, $visitor);
                if ($html !== null) {
                    $out[] = ['title' => $section->title(), 'html' => $html, 'failed' => false];
                }
            } catch (\Throwable $e) {
                UsersExtensions::failed($section, $e);
                $out[] = ['title' => self::titleOf($section, $words), 'html' => null, 'failed' => true];
            }
        }

        return $out;
    }

    /** @return list<array{name: string, label: string, confirm: ?string}> */
    private static function actions(PlatformUser $user, UserPrincipal $visitor): array
    {
        $out = [];
        foreach (UsersExtensions::actions() as $action) {
            try {
                if ($action->offers($user, $visitor)) {
                    $out[] = ['name' => $action->name(), 'label' => $action->label(), 'confirm' => $action->confirm()];
                }
            } catch (\Throwable $e) {
                UsersExtensions::failed($action, $e);
            }
        }

        return $out;
    }

    private static function titleOf(UserCardSectionInterface $section, OsWords $words): string
    {
        try {
            return $section->title();
        } catch (\Throwable) {
            return $words->say('os.users.section');
        }
    }
}
