<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Handler\PayloadHandler;

use Semitexa\Auth\Context\AuthContextStore;
use Semitexa\Core\Attribute\AsPayloadHandler;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Contract\TypedHandlerInterface;
use Semitexa\Os\Application\Payload\Request\UsersAppPayload;
use Semitexa\Os\Application\Resource\Response\UsersAppResource;
use Semitexa\Os\Application\Service\UsersExtensions;
use Semitexa\Os\Domain\Contract\Users\UserCardSectionInterface;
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
            ['displayName' => $user->getDisplayName(), 'role' => $user->getRole()->value, 'status' => $user->getStatus()->value],
            UserAdministration::mayManage($visitor),
            $visitor === null ? [] : self::sections($user, $visitor),
            $visitor === null ? [] : self::actions($user, $visitor),
        );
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
