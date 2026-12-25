<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Handler\PayloadHandler;

use Semitexa\Core\Attribute\AsPayloadHandler;
use Semitexa\Core\Attribute\InjectAsMutable;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Contract\TypedHandlerInterface;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Core\Session\SessionInterface;
use Semitexa\Os\Application\Payload\Request\ActEnterPayload;
use Semitexa\Os\Application\Payload\Request\ActStartPayload;
use Semitexa\Os\Application\Service\OsAdminSession;
use Semitexa\Os\Application\Service\OsSiteAddress;
use Semitexa\Os\Application\Service\OsWords;
use Semitexa\Platform\User\Application\Service\ActingAsUser;
use Semitexa\Platform\User\Domain\Contract\PlatformUserRepositoryInterface;
use Semitexa\Platform\User\Domain\Enum\AccountRefusal;
use Semitexa\Platform\User\Domain\Exception\ActRefusedException;

/** Starts acting as a user and answers where the desktop goes on as them: the one-time link on their site. */
#[AsPayloadHandler(payload: ActStartPayload::class, resource: ResourceResponse::class)]
final class ActStartHandler implements TypedHandlerInterface
{
    #[InjectAsMutable]
    protected SessionInterface $session;

    #[InjectAsReadonly]
    protected OsAdminSession $admins;

    #[InjectAsReadonly]
    protected PlatformUserRepositoryInterface $users;

    #[InjectAsReadonly]
    protected ActingAsUser $acts;

    #[InjectAsReadonly]
    protected OsSiteAddress $sites;

    public function handle(ActStartPayload $payload, ResourceResponse $resource): ResourceResponse
    {
        $words = OsWords::ofConsole();
        $session = isset($this->session) ? $this->session : null;
        $owner = $this->admins->current($session);
        $user = $payload->getUserId() === '' ? null : $this->users->findById($payload->getUserId());
        if ($owner === null || $user === null) {
            return self::refused($resource, $owner === null ? $words->say('os.users.said.sign-in-first') : $words->why(AccountRefusal::NoSuchUser));
        }
        $site = $this->sites->of($user->getTenantId());
        if ($site === null && ActingAsUser::whyNot($owner, $user) === null) {
            return self::refused($resource, $words->say('os.users.said.unknown-site', ['site' => $user->getTenantId()]));
        }
        if ($site !== null && $site !== '' && $this->sites->hereFromElsewhere() === null) {
            return self::refused($resource, $words->say($this->sites->here() === '' ? 'os.users.said.no-way-back' : 'os.users.said.no-way-back-to-site'));
        }
        try {
            $started = $this->acts->start(
                $owner,
                (string) $this->admins->signInHandle($session),
                OsAdminSession::lifetimeSeconds(),
                $user,
                $payload->getReason(),
                $payload->getMinutes(),
                new \DateTimeImmutable(),
            );
        } catch (ActRefusedException $e) {
            return self::refused($resource, $words->why($e->why, $e->params));
        }

        return OsJsonAnswer::of($resource, 201, [
            'ok' => true,
            'url' => $site . ActEnterPayload::PATH . '?' . http_build_query(['link' => $started['token'], 'from' => $this->sites->here()]),
        ]);
    }

    private static function refused(ResourceResponse $resource, string $why): ResourceResponse
    {
        return OsJsonAnswer::of($resource, 422, ['error' => $why]);
    }
}
