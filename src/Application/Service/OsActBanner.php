<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Service;

use Semitexa\Auth\Context\AuthContextStore;
use Semitexa\Core\Attribute\AsService;
use Semitexa\Core\Attribute\SatisfiesServiceContract;
use Semitexa\Core\Csrf\CsrfField;
use Semitexa\Core\Lifecycle\CurrentRequestStore;
use Semitexa\Os\Application\Payload\Request\ActLeavePayload;
use Semitexa\Platform\User\Auth\UserPrincipal;
use Semitexa\Ssr\Domain\Contract\PageDocumentContributorInterface;

/**
 * Says on every page, the site's own included, that an owner is acting as a user, and holds the
 * way back. A page in a frame is left alone: the page around it says so already.
 */
#[AsService]
#[SatisfiesServiceContract(of: PageDocumentContributorInterface::class)]
final class OsActBanner implements PageDocumentContributorInterface
{
    public function bodyEnd(): string
    {
        $principal = AuthContextStore::getUser();
        if (!$principal instanceof UserPrincipal || $principal->act === null || CurrentRequestStore::get()?->getHeader('Sec-Fetch-Dest') === 'iframe') {
            return '';
        }
        $enc = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
        $until = $principal->act->endsAt->setTimezone(new \DateTimeZone('UTC'))->format('H:i');

        // In the middle of the shell's top bar, or under it where the bar has no room to spare.
        return '<form method="post" action="' . ActLeavePayload::PATH . '" role="status" data-os-acting style="position:fixed;left:50%;top:clamp(6px,calc((1200px - 100vw) * 99),66px);width:max-content;transform:translateX(-50%);z-index:2147483000;'
            . 'display:flex;flex-wrap:wrap;align-items:center;justify-content:center;gap:4px 12px;box-sizing:border-box;max-width:calc(100vw - 16px);margin:0;padding:5px 6px 5px 14px;border-radius:12px;'
            . 'background:#b45309;color:#fff;font:500 13px/1.4 system-ui,sans-serif;box-shadow:0 2px 10px rgba(0,0,0,.35);">'
            . '<span style="overflow-wrap:anywhere;">Signed in as ' . $enc($principal->getDisplayName()) . ' until ' . $until . ' UTC</span>'
            . CsrfField::hiddenInput()
            . '<button type="submit" style="border:0;border-radius:8px;padding:4px 12px;background:#fff;color:#7c2d12;font:inherit;font-weight:600;cursor:pointer;">Back to my console</button>'
            . '</form>';
    }
}
