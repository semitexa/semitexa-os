<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Service;

use Semitexa\Auth\Context\AuthContextStore;
use Semitexa\Core\Attribute\AsService;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Attribute\SatisfiesServiceContract;
use Semitexa\Core\Csrf\CsrfField;
use Semitexa\Core\Lifecycle\CurrentRequestStore;
use Semitexa\Os\Application\Payload\Request\ActLeavePayload;
use Semitexa\Platform\User\Auth\UserPrincipal;
use Semitexa\Ssr\Application\Service\Asset\AssetManager;
use Semitexa\Ssr\Domain\Contract\PageDocumentContributorInterface;

/**
 * Says on every page, the site's own included, that an owner is acting as a user, and holds the
 * way back. A page in a frame is left alone: the page around it says so already. The desktop also
 * says there, in a dialog, that a one-time link came too late (ActEnterHandler).
 */
#[AsService]
#[SatisfiesServiceContract(of: PageDocumentContributorInterface::class)]
final class OsActBanner implements PageDocumentContributorInterface
{
    /** The query of the desktop's address after a link that no longer works. */
    public const string LATE = 'act=late';

    #[InjectAsReadonly]
    protected OsAuthPolicy $policy;

    public function bodyEnd(): string
    {
        return $this->late() . self::acting();
    }

    private function late(): string
    {
        $request = CurrentRequestStore::get();
        if ($request === null || $request->getPath() !== $this->policy->shellPath() || $request->getQueryString() !== self::LATE) {
            return '';
        }

        $words = OsWords::ofConsole();

        return '<dialog data-act-late lang="' . $words->lang() . '" aria-labelledby="act-late-title" style="max-width:min(420px,calc(100vw - 32px));box-sizing:border-box;padding:20px;border:1px solid rgba(127,127,127,.35);border-radius:14px;background:#111827;color:#f3f4f6;font:400 14px/1.5 system-ui,sans-serif;">'
            . '<h2 id="act-late-title" style="margin:0 0 8px;font-size:17px;">' . $words->html('os.act.late') . '</h2>'
            . '<p style="margin:0 0 16px;">' . $words->html('os.act.late-note') . '</p>'
            . '<form method="dialog" style="margin:0;text-align:right;"><button style="border:0;border-radius:8px;padding:7px 18px;background:#f3f4f6;color:#111827;font:inherit;font-weight:600;cursor:pointer;">' . $words->html('os.act.ok') . '</button></form>'
            . '</dialog><script src="' . htmlspecialchars(AssetManager::getUrl('js/act-late.js', 'os'), ENT_QUOTES, 'UTF-8') . '" defer></script>';
    }

    private static function acting(): string
    {
        $principal = AuthContextStore::getUser();
        if (!$principal instanceof UserPrincipal || $principal->act === null || CurrentRequestStore::get()?->getHeader('Sec-Fetch-Dest') === 'iframe') {
            return '';
        }
        $words = OsWords::ofConsole();
        $until = $principal->act->endsAt->setTimezone(new \DateTimeZone('UTC'))->format('H:i');

        // In the middle of the shell's top bar, or under it where the mode switch is there
        // (shell.css sets --os-act-top) or the bar has no room to spare.
        return '<form method="post" action="' . ActLeavePayload::PATH . '" role="status" lang="' . $words->lang() . '" data-os-acting="' . OsWords::escaped($principal->act->id) . '" style="position:fixed;left:50%;top:var(--os-act-top,clamp(6px,calc((1200px - 100vw) * 99),66px));width:max-content;transform:translateX(-50%);z-index:2147483000;'
            . 'display:flex;flex-wrap:wrap;align-items:center;justify-content:center;gap:4px 12px;box-sizing:border-box;max-width:calc(100vw - 16px);margin:0;padding:5px 6px 5px 14px;border-radius:12px;'
            . 'background:#b45309;color:#fff;font:500 13px/1.4 system-ui,sans-serif;box-shadow:0 2px 10px rgba(0,0,0,.35);">'
            . '<span style="overflow-wrap:anywhere;">' . $words->html('os.act.signed-in-as', ['name' => $principal->getDisplayName(), 'time' => $until]) . '</span>'
            . CsrfField::hiddenInput()
            . '<button type="submit" style="border:0;border-radius:8px;padding:4px 12px;background:#fff;color:#7c2d12;font:inherit;font-weight:600;cursor:pointer;">' . $words->html('os.act.back') . '</button>'
            . '</form>';
    }
}
