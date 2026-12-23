<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Handler\PayloadHandler;

use Semitexa\Auth\Context\AuthContextStore;
use Semitexa\Core\Attribute\AsPayloadHandler;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Contract\TypedHandlerInterface;
use Semitexa\Core\Log\FallbackErrorLogger;
use Semitexa\Os\Application\Payload\Request\UsersAppPayload;
use Semitexa\Os\Application\Resource\Response\UsersAppResource;
use Semitexa\Os\Application\Service\UsersExtensions;
use Semitexa\Os\Domain\Contract\Users\UserCardSectionInterface;
use Semitexa\Os\Application\Service\OsPersonalTokens;
use Semitexa\Platform\User\Application\Service\ActingAsUser;
use Semitexa\Platform\User\Application\Service\UserAdministration;
use Semitexa\Platform\User\Auth\UserPrincipal;
use Semitexa\Platform\User\Domain\Contract\PlatformUserRepositoryInterface;
use Semitexa\Platform\User\Domain\Model\PlatformUser;

/**
 * The Users window. Without a ref, the page is the grid (rows from UsersFeed).
 * With one, it is that user's card, for someone who may see them; anyone else
 * is told there is no such user (404), so ids of other sites are not confirmed.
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
        $visitor = AuthContextStore::getUser();
        $visitor = $visitor instanceof UserPrincipal ? $visitor : null;
        if ($payload->getRef() === '') {
            return $resource->asList($visitor !== null);
        }

        $user = $this->users->findById($payload->getRef());
        if ($user === null || !UserAdministration::maySee($visitor, $user->getRole()->value, $user->getTenantId())) {
            $resource->setStatusCode(404);

            return $resource->asMissing($payload->getRef());
        }

        $utc = new \DateTimeZone('UTC');

        return $resource->asCard(
            [
                'id' => $user->getId(),
                'email' => $user->getEmail(),
                'name' => $user->getDisplayName(),
                'role' => $user->getRole()->value,
                'status' => $user->getStatus()->value,
                'site' => $user->getTenantId(),
                'createdAt' => $user->getCreatedAt()->setTimezone($utc)->format('Y-m-d H:i') . ' UTC',
                'lastLoginAt' => $user->getLastLoginAt()?->setTimezone($utc)->format('Y-m-d H:i') . ($user->getLastLoginAt() !== null ? ' UTC' : ''),
                'self' => $visitor !== null && $visitor->getId() === $user->getId(),
            ],
            ['displayName' => $user->getDisplayName(), 'email' => $user->getEmail(), 'role' => $user->getRole()->value, 'status' => $user->getStatus()->value],
            UserAdministration::mayManage($visitor),
            $visitor === null ? [] : self::sections($user, $visitor),
            $visitor === null ? [] : self::actions($user, $visitor),
        )->withActs($visitor?->isOwner() === true && !$user->isOwner() ? $this->acts($visitor->user, $user) : null);
    }

    /**
     * For an owner: whether they may sign in as this user, and the times one did.
     *
     * @return array{refusal: ?string, past: list<array{who: string, reason: string, from: string, until: string, live: bool, done: list<array{at: string, action: string}>}>, failed: bool}|null
     */
    private function acts(PlatformUser $owner, PlatformUser $user): ?array
    {
        if (!isset($this->acts)) {
            return null;
        }
        $utc = new \DateTimeZone('UTC');
        $now = new \DateTimeImmutable();
        $past = $agents = [];
        try {
            foreach ($this->acts->acts($user->getId(), 20, forAgents: false) as $act) {
                $past[] = [
                    'who' => $act->actorId === $owner->getId() ? 'You' : ($this->users->findById($act->actorId)?->getEmail() ?? 'A deleted account'),
                    'reason' => $act->reason,
                    'from' => $act->startedAt->setTimezone($utc)->format('Y-m-d H:i'),
                    'until' => ($act->endedAt ?? $act->endsAt)->setTimezone($utc)->format('Y-m-d H:i') . ' UTC',
                    'live' => !$act->isOver($now),
                    'done' => array_map(static fn (array $d): array => ['at' => $d['at']->setTimezone($utc)->format('H:i:s'), 'action' => $d['action']], $this->acts->done($act->id, 200)),
                ];
            }
            $over = 0;
            foreach (isset($this->tokens) ? $this->tokens->agents($user) : [] as ['act' => $act, 'token' => $token]) {
                // Every live one is there to be revoked; of those that ended, the latest.
                $live = !$act->isOver($now) && !$token->isRevoked();
                if (!$live && ++$over > 20) {
                    continue;
                }
                $used = $token->getLastUsedAt();
                $agents[] = [
                    'id' => $token->getId(),
                    'name' => $token->getClientName(),
                    'who' => $act->actorId === $owner->getId() ? 'You' : ($this->users->findById($act->actorId)?->getEmail() ?? 'A deleted account'),
                    'until' => ($act->endedAt ?? $act->endsAt)->setTimezone($utc)->format('Y-m-d H:i') . ' UTC',
                    'used' => $used === null ? null : $used->setTimezone($utc)->format('Y-m-d H:i') . ' UTC',
                    'live' => $live,
                    'done' => array_map(static fn (array $d): array => ['at' => $d['at']->setTimezone($utc)->format('Y-m-d H:i:s'), 'action' => $d['action']], $this->acts->done($act->id, 100, latest: true)),
                ];
            }
        } catch (\Throwable $e) {
            FallbackErrorLogger::log('A user card could not read who signed in as the user', ['error' => $e->getMessage()]);

            return ['refusal' => null, 'past' => [], 'agents' => [], 'failed' => true];
        }

        return ['refusal' => ActingAsUser::refusal($owner, $user), 'past' => $past, 'agents' => $agents, 'failed' => false];
    }

    /**
     * The modules' sections of this card: a section that throws is named
     * unavailable, and the rest of the card still renders.
     *
     * @return list<array{title: string, html: ?string, failed: bool}>
     */
    private static function sections(PlatformUser $user, UserPrincipal $visitor): array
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
                $out[] = ['title' => self::titleOf($section), 'html' => null, 'failed' => true];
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

    private static function titleOf(UserCardSectionInterface $section): string
    {
        try {
            return $section->title();
        } catch (\Throwable) {
            return 'A section';
        }
    }
}
