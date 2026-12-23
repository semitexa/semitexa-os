<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Handler\PayloadHandler;

use Semitexa\Core\Attribute\AsPayloadHandler;
use Semitexa\Core\Attribute\InjectAsMutable;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Contract\TypedHandlerInterface;
use Semitexa\Core\Http\CspNonce;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Core\Session\SessionInterface;
use Semitexa\Os\Application\Payload\Request\SettingsAppPayload;
use Semitexa\Api\Domain\Model\MachineCredential;
use Semitexa\Api\Domain\Model\OAuthGrant;
use Semitexa\Os\Application\Service\OsAdminSession;
use Semitexa\Os\Application\Service\OsConnectedApps;
use Semitexa\Os\Application\Service\OsPersonalTokens;
use Semitexa\Os\Application\Service\OsPreferences;
use Semitexa\Os\Application\Service\OsHomeApp;
use Semitexa\Os\Application\Service\OsProductName;
use Semitexa\Os\Application\Service\OsUiApps;
use Semitexa\Os\Application\Service\OsRegistration;
use Semitexa\Os\Application\Service\SkinStore;
use Semitexa\Core\Log\FallbackErrorLogger;
use Semitexa\Platform\User\Application\Service\ActingAsUser;
use Semitexa\Platform\User\Application\Service\ProductName;
use Semitexa\Platform\User\Application\Service\SecurityJournal;
use Semitexa\Platform\User\Application\Service\SignInRegistry;
use Semitexa\Platform\User\Domain\Enum\SecurityEventKind;
use Semitexa\Platform\User\Domain\Enum\UserRole;
use Semitexa\Platform\User\Domain\Model\PlatformUser;
use Semitexa\Platform\User\Domain\Model\UserAct;
use Semitexa\Platform\User\Domain\Model\SecurityEvent;
use Semitexa\Platform\User\Domain\Model\SignIn;
use Semitexa\Ssr\Application\Service\Asset\AssetManager;

/**
 * Renders the Settings dialog body — the OS personalisation form (the
 * assistant's name and the user's own name) and, for a signed-in account, its
 * password. Standalone HTML embedded as an
 * iframe by the Focus zone (web mode) or opened as its own native window (OS
 * mode). On save it POSTs to /os/preferences — the source of truth — and, in
 * web mode, postMessages the parent shell for an instant update. In OS mode the
 * shell re-syncs from /os/preferences when it regains focus (it is a separate
 * process, so the postMessage cannot reach it).
 */
#[AsPayloadHandler(payload: SettingsAppPayload::class, resource: ResourceResponse::class)]
final class SettingsAppHandler implements TypedHandlerInterface
{
    #[InjectAsReadonly]
    protected OsPreferences $prefs;

    #[InjectAsReadonly]
    protected OsAdminSession $admins;

    #[InjectAsMutable]
    protected SessionInterface $session;

    /** Unset where the handler is built by hand (tests): no registration section then. */
    /** Mutable: it reads the request's host. */
    #[InjectAsMutable]
    protected OsRegistration $registration;

    /** Unset where the handler is built by hand (tests): no sessions section then. */
    #[InjectAsReadonly]
    protected SignInRegistry $signIns;

    /** Unset where built by hand: no security activity section then. */
    #[InjectAsReadonly]
    protected SecurityJournal $journal;

    /** Unset where built by hand: no access tokens section then. */
    #[InjectAsReadonly]
    protected OsPersonalTokens $tokens;

    /** Unset where built by hand: no connected applications then. */
    #[InjectAsReadonly]
    protected OsConnectedApps $connected;

    /** Unset where built by hand: no product name field then. */
    #[InjectAsReadonly]
    protected OsProductName $productName;

    /** Unset where built by hand: no home app field then (both are needed). */
    #[InjectAsReadonly]
    protected OsHomeApp $homeApp;

    #[InjectAsReadonly]
    protected OsUiApps $uiApps;

    /** Unset where built by hand: no site look field then. */
    #[InjectAsReadonly]
    protected SkinStore $skin;

    public function handle(SettingsAppPayload $payload, ResourceResponse $resource): ResourceResponse
    {
        // A signed-in account changes its own password here (POST /os/password).
        // The route had no form: a user whose password an operator issued was
        // sent here after signing in, and nothing else in the console opens
        // for them until they replace it.
        $principal = isset($this->admins) ? $this->admins->principalHere(isset($this->session) ? $this->session : null) : null;
        $user = $principal?->user;
        $act = $principal?->act;

        // The names are the install's, not the person's: a member (not staff)
        // is shown the password form only, neither the names nor their Save.
        $staff = $user === null || $user->getRole()->isStaff();
        $prefs = $staff ? $this->prefs->all() : ['assistant_name' => '', 'user_name' => ''];
        $enc = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
        $namesJson = (string) json_encode(
            $staff ? ['assistant' => $prefs['assistant_name'], 'user' => $prefs['user_name']] : new \stdClass(),
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG,
        );
        $mustChange = $user !== null && $act === null && $user->isPasswordIssuedByOperator();
        $passwordSection = $user === null || $act !== null ? '' : str_replace('%MUST_CHANGE%', $mustChange ? '1' : '0', self::PASSWORD_SECTION);
        $registrationSection = $this->registrationSection($user?->getRole(), $enc);
        // Not while an issued password must be replaced: the gate opens Settings to such a
        // session for the password form only, not for the account's records (review, os#60).
        $securitySection = match (true) {
            $user === null || $mustChange => '',
            // An owner acting as the user: the password, the sessions and the journal are the user's own.
            $act !== null => $this->tokensSection($user, $enc, $act),
            default => $this->securitySection($user, $enc),
        };
        $notice = $mustChange
            ? '<div class="notice">Your password was set by your operator. Choose your own to use the console.</div>'
            : '';

        $html = <<<'HTML'
<!DOCTYPE html>
<html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Settings</title>
<link href="https://fonts.googleapis.com/css2?family=IBM+Plex+Sans:wght@400;500;600&display=swap" rel="stylesheet">
<style>
  *{box-sizing:border-box} html,body{margin:0;height:100%}
  body{font-family:'IBM Plex Sans',system-ui,sans-serif;background:var(--bg);color:var(--text);padding:26px 26px 22px;font-size:14px}
  h2{margin:0 0 2px;font-size:16px;font-weight:600;color:var(--strong)}
  .sub{color:var(--mute);font-size:12px;margin-bottom:22px}
  .field{margin-bottom:18px}
  label{display:block;font-size:12px;color:var(--text3);margin-bottom:7px}
  input,select{width:100%;background:var(--well);border:1px solid rgba(var(--line-rgb),.22);border-radius:9px;padding:11px 13px;color:var(--strong);font:inherit;outline:none}
  input:focus,select:focus{border-color:var(--accent)}
  .actions{display:flex;align-items:center;gap:12px;margin-top:4px}
  button{background:var(--accent);border:none;border-radius:9px;padding:11px 20px;color:var(--btn-text);font:inherit;font-weight:600;cursor:pointer}
  button:disabled{opacity:.5;cursor:default}
  .hint{font-size:12px;min-height:16px}
  .ok{color:var(--ok)} .err{color:var(--err)}
  .note{margin-top:20px;font-size:11px;color:var(--faint);line-height:1.5}
  .notice{margin-bottom:20px;padding:11px 13px;border-radius:9px;border:1px solid var(--accent);color:var(--strong);font-size:13px}
  .check{display:flex;align-items:center;gap:9px;font-size:13px;color:var(--text);margin-bottom:8px}
  .check input{width:auto;margin:0}
  h3{margin:28px 0 14px;font-size:14px;font-weight:600;color:var(--strong)}
  .rows{list-style:none;margin:0 0 12px;padding:0}
  .rows li{display:flex;align-items:center;gap:12px;padding:9px 0;border-bottom:1px solid rgba(var(--line-rgb),.14);font-size:13px}
  .rows .what{flex:1;min-width:0;color:var(--strong)}
  .rows .when{display:block;color:var(--mute);font-size:12px;margin-top:2px}
  .rows .tag{font-size:11px;color:var(--accent)}
  .note.tight{margin:0 0 12px}
  .tag.off{color:var(--mute)}
  code{font-family:ui-monospace,monospace;font-size:12px;color:var(--strong)}
  #token-once{margin-top:14px}
  .revoke-hint{display:block;margin-top:2px}
  #token-once code{display:block;margin-top:2px;word-break:break-all;user-select:all}
  #token-once .token-label{display:block;margin-top:10px;font-size:12px;color:var(--mute)}
  button.quiet{background:transparent;border:1px solid rgba(var(--line-rgb),.3);color:var(--text);padding:6px 12px;font-weight:500}
  :root{color-scheme:dark;--bg:#0c1020;--well:#0a0d18;--text:#cdd9ee;--strong:#eaf2ff;--mute:#6f7d99;--text3:#a8b4cc;--faint:#5b6782;
    --accent:#37b7ff;--btn-text:#04121f;--line-rgb:148,163,184;--ok:#5eead4;--err:#ff9aab}
  :root[data-mode=light]{color-scheme:light;--bg:#f4f7fb;--well:#ffffff;--text:#243447;--strong:#16222e;--mute:#5b6c82;--text3:#3b4c61;--faint:#8593a8;
    --accent:#1e7fb8;--btn-text:#ffffff;--line-rgb:100,116,139;--ok:#0e8a72;--err:#b13a52}
</style><script src="__THEME_SYNC_JS__"></script>
</head>
<body>
  <h2>Settings</h2>
  <div class="sub">Personalise your OS.</div>
  %NOTICE%
  %NAMES_SECTION%
  %PASSWORD_SECTION%
  %SECURITY_SECTION%
  %REGISTRATION_SECTION%
<script type="application/json" id="settings-names">%NAMES_JSON%</script>
<script src="__SETTINGS_APP_JS__"></script>
</body></html>
HTML;

        $names = <<<'HTML'
  <div class="field">
    <label for="assistant">Assistant name</label>
    <input id="assistant" value="%ANAME_ATTR%" maxlength="24" autocomplete="off" spellcheck="false" placeholder="Solomiia">
  </div>
  <div class="field">
    <label for="user">Your name</label>
    <input id="user" value="%UNAME_ATTR%" maxlength="24" autocomplete="off" spellcheck="false" placeholder="What should I call you?">
  </div>
  <div class="actions"><button id="save">Save</button><span class="hint" id="hint"></span></div>
  <div class="note">You can also just say it: “call yourself Jarvis”, or “my name is Alex”.</div>
HTML;
        $html = str_replace('%NAMES_SECTION%', $staff ? $names : '', $html);

        // strtr, one pass: the names are user input and must not be scanned
        // for the placeholders that come after them.
        $html = strtr($html, [
            '%ANAME_ATTR%' => $enc($prefs['assistant_name']),
            '%UNAME_ATTR%' => $enc($prefs['user_name']),
            '%NAMES_JSON%' => $namesJson,
            '%NOTICE%' => $notice,
            '%PASSWORD_SECTION%' => $passwordSection,
            '%REGISTRATION_SECTION%' => $registrationSection,
            '%SECURITY_SECTION%' => $securitySection,
            '__THEME_SYNC_JS__' => AssetManager::getUrl('js/app-theme-sync.js', 'os'),
            '__SETTINGS_APP_JS__' => AssetManager::getUrl('js/settings-app.js', 'os'),
        ]);

        return $resource
            ->setContent(CspNonce::stamp($html))
            ->setHeader('Content-Type', 'text/html; charset=utf-8')
            // The account's sessions and security activity: never kept by the browser, so a back
            // button after signing out shows nothing of them (review, os#60).
            ->setHeader('Cache-Control', 'no-store');
    }

    /**
     * Whether strangers may make their own account here: the site's owner or
     * admin decides, an editor and a member are not shown it.
     *
     * @param \Closure(string): string $enc
     */
    private function registrationSection(?UserRole $role, \Closure $enc): string
    {
        if (!isset($this->registration) || ($role !== UserRole::Owner && $role !== UserRole::Admin)) {
            return '';
        }
        // The switch shows what the site chose, the hint whether it can work: shown
        // from isOpen(), a site opened before its mailer went away read as closed and
        // could not be closed, then opened again by itself once the mailer was back
        // (review, os#58).
        $opened = $this->registration->openedBySite();
        $why = $this->registration->whyClosed();

        return $this->productNameField($enc) . $this->homeAppField($enc) . $this->siteSkinField($enc) . strtr(self::REGISTRATION_SECTION, [
            '%CHECKED%' => $opened ? ' checked' : '',
            '%WHY%' => $why === null ? '' : $enc(($opened ? 'Opened, but it does not work here: ' : 'Cannot open here: ') . $why . '.'),
        ]);
    }

    /**
     * The site's product name (tk-osbase-product-branding): what the shell's title, the sign-in
     * page and the account mails say. Owner or admin only, like registration beside it.
     *
     * @param \Closure(string): string $enc
     */
    private function productNameField(\Closure $enc): string
    {
        if (!isset($this->productName)) {
            return '';
        }
        $default = $this->productName->installDefault();
        try {
            $current = $this->productName->storedSiteName();
        } catch (\Throwable) {
            $current = null; // unread: no editor that could save a blank over the stored name
        }

        return strtr(self::PRODUCT_NAME_SECTION, [
            '%VALUE%' => $enc($current ?? ''),
            '%MAX%' => (string) ProductName::MAX,
            '%PLACEHOLDER%' => $enc($default !== '' ? $default : 'Semitexa OS'),
            '%DISABLED%' => $current === null ? ' disabled' : '',
            '%HINT_CLASS%' => $current === null ? 'hint err' : 'hint',
            '%HINT%' => $current === null
                ? 'The saved name could not be read, so it cannot be changed now. Reload to try again.'
                : 'Shown in the window title, on the sign-in page and in the mails your members get.',
        ]);
    }

    /**
     * The app the site opens on arrival (tk-osbase-product-branding): chosen from the apps
     * this owner or admin can open, and opened for each person whose own list holds it.
     *
     * @param \Closure(string): string $enc
     */
    private function homeAppField(\Closure $enc): string
    {
        if (!isset($this->homeApp, $this->uiApps)) {
            return '';
        }
        $chosen = $this->homeApp->chosen();
        $apps = $this->uiApps->for(isset($this->session) ? $this->session : null);
        $options = '<option value=""' . ($chosen === '' ? ' selected' : '') . '>None: the launcher</option>';
        foreach ($apps as $app) {
            $options .= '<option value="' . $enc($app) . '"' . ($app === $chosen ? ' selected' : '') . '>' . $enc($app) . '</option>';
        }
        if ($chosen !== '' && !in_array($chosen, $apps, true)) {
            $options .= '<option value="' . $enc($chosen) . '" selected>' . $enc($chosen) . ' (not installed)</option>';
        }

        return str_replace('%OPTIONS%', $options, self::HOME_APP_SECTION);
    }

    /**
     * The site's look (tk-osbase-product-branding): the owner or admin shares their own skin as
     * what everyone sees until they pick one of their own, or clears it.
     *
     * @param \Closure(string): string $enc
     */
    private function siteSkinField(\Closure $enc): string
    {
        if (!isset($this->skin)) {
            return '';
        }
        $label = $this->skin->siteDefaultLabel();

        return strtr(self::SITE_SKIN_SECTION, [
            '%NOW%' => $enc($label ?? 'The default look'),
            '%CLEAR_HIDDEN%' => $label === null ? ' hidden' : '',
        ]);
    }

    /**
     * The account's live sessions, this one marked, each with an End button, and its recent
     * security events. Only this account's (the registry and the journal read by its id), and
     * never a session's handle or cookie: a row is named by the random id its list gives it.
     *
     * @param \Closure(string): string $enc
     */
    private function securitySection(PlatformUser $user, \Closure $enc): string
    {
        $html = $this->connectedSection($user, $enc) . $this->tokensSection($user, $enc);
        if (isset($this->signIns)) {
            try {
                $list = $this->signIns->list($user, (string) $this->admins->signInHandle(isset($this->session) ? $this->session : null), OsAdminSession::lifetimeSeconds(), new \DateTimeImmutable());
                $rows = array_map(fn (SignIn $s): string => $this->sessionRow($s, $enc), $list);
                $others = count(array_filter($list, static fn (SignIn $s): bool => !$s->current));
                $html .= '<h3>Sessions</h3><ul class="rows" id="sessions">' . implode('', $rows) . '</ul>'
                    . '<div class="actions">'
                    . ($others > 0 ? '<button id="end-others" class="quiet" type="button">End all other sessions</button>' : '')
                    . '<span class="hint" id="sessions-hint"></span></div>';
            } catch (\Throwable $e) {
                FallbackErrorLogger::log('Settings could not list the account\'s sessions', ['error' => $e->getMessage()]);
                $html .= '<h3>Sessions</h3><div class="hint err">Your sessions could not be read just now.</div>';
            }
        }
        if (isset($this->journal)) {
            try {
                $events = array_map(fn (SecurityEvent $e): string => $this->eventRow($e, $enc), $this->journal->of($user->getId(), 30));
                $html .= '<h3>Security activity</h3>'
                    . ($events === [] ? '<div class="hint">Nothing yet.</div>' : '<ul class="rows" id="security-activity">' . implode('', $events) . '</ul>');
            } catch (\Throwable $e) {
                FallbackErrorLogger::log('Settings could not read the account\'s security journal', ['error' => $e->getMessage()]);
                $html .= '<h3>Security activity</h3><div class="hint err">Your security activity could not be read just now.</div>';
            }
        }

        return $html;
    }

    /**
     * The applications the account let work as itself; nothing at all while there are none.
     *
     * @param \Closure(string): string $enc
     */
    private function connectedSection(PlatformUser $user, \Closure $enc): string
    {
        if (!isset($this->connected)) {
            return '';
        }
        try {
            $rows = array_map(fn (OAuthGrant $g): string => $this->connectedRow($g, $enc), $this->connected->of($user));
        } catch (\Throwable $e) {
            FallbackErrorLogger::log('Settings could not list the account\'s connected applications', ['error' => $e->getMessage()]);

            return '<h3>Connected applications</h3><div class="hint err">Your connected applications could not be read just now.</div>';
        }

        return $rows === [] ? '' : '<h3>Connected applications</h3>'
            . '<div class="note tight">You let these work as you, with your tools and your data. One you end stops at once.</div>'
            . '<ul class="rows" id="connected">' . implode('', $rows) . '</ul>';
    }

    /** @param \Closure(string): string $enc */
    private function connectedRow(OAuthGrant $grant, \Closure $enc): string
    {
        // Written when the application renews its access, about once an hour of work; a request does not
        // write it. So it is called a renewal, and its absence says nothing.
        $renewed = $grant->getLastUsedAt();

        return '<li><span class="what">' . $enc($grant->getClientName())
            . '<span class="when">Connected ' . self::when($grant->getCreatedAt()) . ($renewed === null ? '' : ' · access renewed ' . self::when($renewed)) . '</span></span>'
            . '<button class="quiet end-connection" type="button" data-connection="' . $enc($grant->getId()) . '">End</button></li>';
    }

    /**
     * The account's personal access tokens for its own agent, and a form for a new one; the
     * secret itself is answered once by POST /os/tokens and never rendered here.
     *
     * @param \Closure(string): string $enc
     */
    private function tokensSection(PlatformUser $user, \Closure $enc, ?UserAct $act = null): string
    {
        if (!isset($this->tokens)) {
            return '';
        }
        $made = OsPersonalTokens::areMadeInSettings();
        try {
            $held = $this->tokens->of($user, $act);
            // Switched off, the section is gone; a token that still works stays in sight, to revoke.
            $held = $made ? $held : array_values(array_filter($held, static fn (MachineCredential $c): bool => $c->isActive()));
            $rows = array_map(fn (MachineCredential $c): string => $this->tokenRow($c, $enc), $held);
        } catch (\Throwable $e) {
            FallbackErrorLogger::log('Settings could not list the account\'s access tokens', ['error' => $e->getMessage()]);

            return '<h3>Access tokens</h3><div class="hint err">Your access tokens could not be read just now.</div>';
        }

        $list = $rows === [] ? '' : '<ul class="rows" id="tokens">' . implode('', $rows) . '</ul>';
        if (!$made || !$this->tokens->offered($user)) {
            // Without MCP (or for an Owner) tokens already held are still listed, to revoke.
            return $list === '' ? '' : '<h3>Access tokens</h3>' . $list;
        }

        return '<h3>Access tokens</h3>'
            . '<div class="note tight">' . ($act === null
                ? 'Let your own AI agent act as you: it gets your tools and your data, nothing more.'
                : 'A token for your agent to work as this user. It goes on after you leave, for the time you choose; what it does is recorded as yours. Take it back here or on the user\'s card in Users.') . ' Give it the token as <code>Authorization: Bearer …</code> for <code class="mcp-url">/mcp</code>.</div>'
            . $list
            . '<form id="token-form"><div class="field"><label for="token-name">New token</label>'
            . '<input id="token-name" maxlength="60" autocomplete="off" spellcheck="false" placeholder="The agent it is for, e.g. Claude Desktop" required></div>'
            . ($act === null ? '' : self::daysField())
            . '<div class="actions"><button id="create-token" type="submit">Create token</button><span class="hint" id="token-hint"></span></div></form>'
            . '<div class="notice" id="token-once" hidden>Copy it now: it is not shown again.</div>';
    }

    private static function daysField(): string
    {
        $options = array_map(static fn (int $days): string => '<option value="' . $days . '">' . $days . ' days</option>', ActingAsUser::AGENT_DAYS);

        return '<div class="field"><label for="token-days">Works for</label><select id="token-days">' . implode('', $options) . '</select></div>';
    }

    /** @param \Closure(string): string $enc */
    private function tokenRow(MachineCredential $token, \Closure $enc): string
    {
        $used = $token->getLastUsedAt();
        $when = 'Created ' . self::when($token->getCreatedAt()) . ' · ' . ($used === null ? 'never used' : 'last used ' . self::when($used));
        $ends = $token->getExpiresAt();
        if ($ends !== null) {
            $when .= ' · until ' . self::when($ends);
        }
        $action = $token->isRevoked() || $token->isExpired(new \DateTimeImmutable())
            ? '<span class="tag off">' . ($token->isRevoked() ? 'Revoked' : 'Expired') . '</span>'
            : '<button class="quiet revoke-token" type="button" data-token="' . $enc($token->getId()) . '">Revoke</button>';

        return '<li><span class="what">' . $enc($token->getClientName()) . '<span class="when">' . $enc($when) . '</span></span>' . $action . '</li>';
    }

    /** @param \Closure(string): string $enc */
    private function sessionRow(SignIn $signIn, \Closure $enc): string
    {
        $client = $signIn->client === '' ? 'A browser' : $signIn->client;
        $action = $signIn->current
            ? '<span class="tag">This session</span>'
            : '<button class="quiet end-session" type="button" data-session="' . $enc($signIn->id) . '">End</button>';

        return '<li><span class="what">' . $enc($client)
            . '<span class="when">Signed in ' . self::when($signIn->startedAt) . ' · last seen ' . self::when($signIn->lastSeenAt) . '</span></span>'
            . $action . '</li>';
    }

    /** @param \Closure(string): string $enc */
    private function eventRow(SecurityEvent $event, \Closure $enc): string
    {
        $what = match ($event->kind) {
            SecurityEventKind::SignedIn => 'Signed in',
            SecurityEventKind::LockedOut => 'Sign-in locked after failed attempts',
            SecurityEventKind::PasswordChanged => 'Password changed',
            SecurityEventKind::PasswordReset => 'Password reset from an email link',
            SecurityEventKind::EmailVerified => 'Email address verified',
            SecurityEventKind::SessionEnded => 'Sessions ended',
            SecurityEventKind::Disabled => 'Account disabled by an administrator',
            SecurityEventKind::TokenIssued => 'Access token created',
            SecurityEventKind::TokenRevoked => 'Access token revoked',
            // By value, so this file names no case newer than the released enum (token first
            // use ships with platform-user#24) and a kind added later still reads as words.
            default => ucfirst(str_replace('_', ' ', $event->kind->value)),
        };
        $name = $event->detail['name'] ?? null;
        if (is_string($name) && $name !== '') {
            $what .= ': ' . $name;
        }
        // Who let an agent in, by name. Of a changed email `by` is an account id, which says nothing here.
        $by = $event->detail['by'] ?? null;
        if ($event->kind === SecurityEventKind::OwnerConnectedAgent && is_string($by) && $by !== '') {
            $what .= ', by ' . $by;
        }
        $count = $event->detail['sessions_ended'] ?? null;
        if (is_int($count) && $count > 0) {
            $what .= ' (' . $count . ')';
        }
        $where = $event->client === '' ? '' : ' · ' . $event->client;

        return '<li><span class="what">' . $enc($what) . '<span class="when">' . self::when($event->at) . $enc($where) . '</span></span></li>';
    }

    private static function when(\DateTimeImmutable $at): string
    {
        return $at->setTimezone(new \DateTimeZone('UTC'))->format('j M Y, H:i') . ' UTC';
    }

    private const PRODUCT_NAME_SECTION = <<<'HTML'
<h3>Product</h3>
  <form id="product-name-form">
    <div class="field">
      <label for="product-name">Product name</label>
      <input id="product-name" maxlength="%MAX%" value="%VALUE%" placeholder="%PLACEHOLDER%"%DISABLED%>
    </div>
    <div class="actions"><button id="product-name-save" type="submit"%DISABLED%>Save</button><span class="%HINT_CLASS%" id="product-name-hint">%HINT%</span></div>
  </form>
HTML;

    private const HOME_APP_SECTION = <<<'HTML'
  <div class="field">
    <label for="home-app">Home app</label>
    <select id="home-app">%OPTIONS%</select>
    <div class="hint" id="home-app-hint">Opens when someone arrives with nothing open, for everyone who can open it.</div>
  </div>
HTML;

    private const SITE_SKIN_SECTION = <<<'HTML'
  <div class="field">
    <label>Site look</label>
    <span id="site-skin-now">%NOW%</span>
    <div class="actions"><button type="button" id="site-skin-share">Share my skin with the site</button><button type="button" id="site-skin-clear"%CLEAR_HIDDEN%>Clear</button><span class="hint" id="site-skin-hint">Everyone who has not picked a skin of their own sees it.</span></div>
  </div>
HTML;

    private const REGISTRATION_SECTION = <<<'HTML'
<h3>Registration</h3>
  <label class="check" for="registration-open"><input id="registration-open" type="checkbox"%CHECKED%> People can make their own member account on this site</label>
  <div class="hint" id="registration-hint">%WHY%</div>
HTML;

    private const PASSWORD_SECTION = <<<'HTML'
<h3>Password</h3>
  <form id="password-form" data-must-change="%MUST_CHANGE%">
    <div class="field">
      <label for="current-password">Current password</label>
      <input id="current-password" type="password" autocomplete="current-password" required>
    </div>
    <div class="field">
      <label for="new-password">New password</label>
      <input id="new-password" type="password" autocomplete="new-password" required>
    </div>
    <div class="field">
      <label for="repeat-password">New password again</label>
      <input id="repeat-password" type="password" autocomplete="new-password" required>
    </div>
    <div class="actions"><button id="change-password" type="submit">Change password</button><span class="hint" id="password-hint"></span></div>
  </form>
HTML;
}
