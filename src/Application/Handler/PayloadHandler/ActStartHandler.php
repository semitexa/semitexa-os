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
use Semitexa\Platform\User\Application\Service\ActingAsUser;
use Semitexa\Platform\User\Domain\Contract\PlatformUserRepositoryInterface;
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
        $session = isset($this->session) ? $this->session : null;
        $owner = $this->admins->current($session);
        $user = $payload->getUserId() === '' ? null : $this->users->findById($payload->getUserId());
        if ($owner === null || $user === null) {
            return self::refused($resource, $owner === null ? 'Sign in to the console first.' : 'There is no such user.');
        }
        $site = $this->sites->of($user->getTenantId());
        if ($site === null && ActingAsUser::refusal($owner, $user) === null) {
            return self::refused($resource, 'The address of the site ' . $user->getTenantId() . ' is not known here: set its TENANT_…_DOMAIN, or open Users on that site.');
        }
        if ($site !== null && $site !== '' && $this->sites->hereFromElsewhere() === null) {
            $here = $this->sites->here();

            return self::refused($resource, 'There would be no way back: the address of this console is not known. Set ' . ($here === '' ? 'APP_URL' : 'its TENANT_…_DOMAIN') . '.');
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
            return self::refused($resource, $e->getMessage());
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
