<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Handler\PayloadHandler;

use Semitexa\Core\Attribute\AsPayloadHandler;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Contract\TypedHandlerInterface;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Os\Application\Payload\Request\SiteSkinUpdatePayload;
use Semitexa\Os\Application\Service\OsPersonalSetting;
use Semitexa\Os\Application\Service\SkinStore;

/**
 * Shares the owner's or admin's own skin as the site's look, or clears it. Sharing with no skin
 * of one's own is refused: it would read as saved and change nobody's look. So is sharing with no
 * account (a desktop whose sign-in is off): that skin is already everyone's.
 */
#[AsPayloadHandler(payload: SiteSkinUpdatePayload::class, resource: ResourceResponse::class)]
final class SiteSkinUpdateHandler implements TypedHandlerInterface
{
    #[InjectAsReadonly]
    protected SkinStore $skin;

    public function handle(SiteSkinUpdatePayload $payload, ResourceResponse $resource): ResourceResponse
    {
        if ($payload->getAction() === SiteSkinUpdatePayload::CLEAR) {
            $this->skin->clearSiteDefault();
        } elseif (OsPersonalSetting::account() === null) {
            return self::answer($resource, 422, ['ok' => false, 'error' => 'No account is signed in: your skin is already the look of everyone on this console, so there is nothing to share.', 'label' => $this->skin->siteDefaultLabel()]);
        } elseif (!$this->skin->shareAsSiteDefault()) {
            return self::answer($resource, 422, ['ok' => false, 'error' => 'Pick a skin of your own first: that is the look the site shares.', 'label' => $this->skin->siteDefaultLabel()]);
        }

        return self::answer($resource, 200, ['ok' => true, 'label' => $this->skin->siteDefaultLabel()]);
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
