<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Handler\PayloadHandler;

use Semitexa\Core\Attribute\AsPayloadHandler;
use Semitexa\Core\Attribute\InjectAsMutable;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Contract\TypedHandlerInterface;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Core\Session\SessionInterface;
use Semitexa\Os\Application\Payload\Request\HomeAppUpdatePayload;
use Semitexa\Os\Application\Service\OsHomeApp;
use Semitexa\Os\Application\Service\OsUiApps;
use Semitexa\Os\Application\Service\OsWords;

/**
 * Sets the site's home app. Only an app the one choosing can open is taken: a name typed by
 * hand that is no app here would land nobody anywhere and read as saved.
 */
#[AsPayloadHandler(payload: HomeAppUpdatePayload::class, resource: ResourceResponse::class)]
final class HomeAppUpdateHandler implements TypedHandlerInterface
{
    #[InjectAsReadonly]
    protected OsHomeApp $homeApp;

    #[InjectAsReadonly]
    protected OsUiApps $apps;

    #[InjectAsMutable]
    protected SessionInterface $session;

    public function handle(HomeAppUpdatePayload $payload, ResourceResponse $resource): ResourceResponse
    {
        $app = $payload->getApp();
        if ($app !== '' && !in_array($app, $this->apps->for(isset($this->session) ? $this->session : null), true)) {
            return self::answer($resource, 422, ['ok' => false, 'error' => OsWords::ofConsole()->say('os.settings.refused.no-such-app'), 'app' => $this->homeApp->chosen()]);
        }
        $this->homeApp->choose($app);

        return self::answer($resource, 200, ['ok' => true, 'app' => $this->homeApp->chosen()]);
    }

    /** @param array<string, mixed> $body */
    private static function answer(ResourceResponse $resource, int $status, array $body): ResourceResponse
    {
        return $resource
            ->setStatusCode($status)
            ->setContent((string) json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))
            ->setHeader('Content-Type', 'application/json')
            ->setHeader('Cache-Control', 'no-store');
    }
}
