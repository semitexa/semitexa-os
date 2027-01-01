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
use Semitexa\Os\Application\Service\OsAppHead;
use Semitexa\Os\Application\Service\OsClientLabel;
use Semitexa\Os\Application\Service\OsConnectedApps;
use Semitexa\Os\Application\Service\OsLanguages;
use Semitexa\Os\Application\Service\OsPersonalTokens;
use Semitexa\Os\Application\Service\OsPreferences;
use Semitexa\Os\Application\Service\OsHomeApp;
use Semitexa\Os\Application\Service\OsProductName;
use Semitexa\Os\Application\Service\OsUiApps;
use Semitexa\Os\Application\Service\OsRegistration;
use Semitexa\Os\Application\Service\OsWords;
use Semitexa\Os\Application\Service\SettingsSignInWays;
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
 * Renders the Settings dialog body — the OS personalisation form (its language,
 * the assistant's name and the user's own name) and, for a signed-in account, its
 * password. Standalone HTML embedded as an
 * iframe by the Focus zone (web mode) or opened as its own native window (OS
 * mode). Its texts are `os.settings.*` of the language packs ({@see OsWords}).
 * On save it POSTs to /os/preferences — the source of truth — and, in
 * web mode, postMessages the parent shell for an instant update. In OS mode the
 * shell re-syncs from /os/preferences when it regains focus (it is a separate
 * process, so the postMessage cannot reach it).
 */
#[AsPayloadHandler(payload: SettingsAppPayload::class, resource: ResourceResponse::class)]
final class SettingsAppHandler implements TypedHandlerInterface
{
    /** Where the packs keep this page's texts, and those its script says. */
    private const string TEXTS = 'os.settings.';
    private const string SCRIPT_TEXTS = 'os.settings.script.';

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

    /** Unset where built by hand: no ways to sign in then. Mutable: what is offered depends on the request's host. */
    #[InjectAsMutable]
    protected SettingsSignInWays $ways;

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
        $words = new OsWords($this->prefs->language());
        $json = static fn (array $values): string => (string) json_encode((object) $values, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG);
        $mustChange = $user !== null && $act === null && $user->isPasswordIssuedByOperator();
        $passwordSection = match (true) {
            $user === null || $act !== null => '',
            // Made by a sign-in through a provider: there is no current one to type.
            $user->getPasswordHash() === '' => self::heading('password', $words) . '<div class="note tight">' . $words->html('os.settings.password.none') . '</div>',
            default => $words->fill(self::PASSWORD_SECTION, self::TEXTS, ['%MUST_CHANGE%' => $mustChange ? '1' : '0']),
        };
        // Not while an issued password must be replaced (the gate refuses the save), and not to an owner
        // acting as the user: the language is the user's own, as the password is.
        $languageField = $mustChange || $act !== null ? '' : $this->languageField($words);
        $registrationSection = $this->registrationSection($user?->getRole(), $words);
        // Not while an issued password must be replaced: the gate opens Settings to such a
        // session for the password form only, not for the account's records (review, os#60).
        $securitySection = match (true) {
            $user === null || $mustChange => '',
            // An owner acting as the user: the password, the sessions and the journal are the user's own.
            $act !== null => $this->tokensSection($user, $words, $act),
            default => $this->securitySection($user, $words),
        };
        $notice = $mustChange
            ? '<div class="notice">' . $words->html('os.settings.password.issued') . '</div>'
            : '';

        $html = <<<'HTML'
<!DOCTYPE html>
<html lang="%LANG%"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>{{title}}</title>
__APP_HEAD__
<style>
  body.os-app{max-width:720px;margin:0 auto}
  html{background:var(--os-win-body)}
  h3{padding-top:28px;border-top:1px solid var(--os-hairline)}
  .field{margin-bottom:18px}
  .field label{display:block;margin-bottom:8px}
  .field input,.field select{width:100%}
  .actions{display:flex;flex-wrap:wrap;align-items:center;gap:12px;margin-top:4px}
  .hint{font-size:14px;min-height:21px;color:var(--os-text-mute)}
  .ok{color:var(--os-ok)} .err{color:var(--os-danger)}
  .note{margin-top:18px;font-size:14px;color:var(--os-text-mute)}
  .note.tight{margin:0 0 14px}
  .notice{margin-bottom:24px;padding:14px 16px;border-radius:12px;border:1px solid var(--accent);background:rgba(var(--accent-rgb),.08);color:var(--os-text)}
  body.os-app .check{display:flex;align-items:center;gap:10px;font-size:15px;color:var(--os-text-2);margin-bottom:8px}
  .rows{list-style:none;margin:0 0 16px;padding:0 18px;background:var(--os-card);border:1px solid var(--os-hairline);border-radius:14px}
  .rows li{display:flex;align-items:center;gap:14px;padding:14px 0}
  .rows li+li{border-top:1px solid var(--os-hairline)}
  .rows .what{flex:1;min-width:0;color:var(--os-text);overflow-wrap:anywhere}
  .rows .when{display:block;color:var(--os-text-mute);font-size:13px;margin-top:2px}
  .rows button{min-height:34px;padding:0 14px}
  .tag{font-size:13px;color:var(--accent)} .tag.off{color:var(--os-text-mute)}
  .revoke-hint{display:block;margin-top:2px}
  #product-name-form{margin-bottom:18px}
  #token-once{margin-top:16px}
  #token-once code{display:block;margin-top:4px;color:var(--os-text);word-break:break-all;user-select:all}
  #token-once .token-label{display:block;margin-top:12px;font-size:13px;color:var(--os-text-mute)}
</style>
</head>
<body class="os-app">
  <h2>{{title}}</h2>
  <div class="sub">{{sub}}</div>
  %NOTICE%
  %LANGUAGE_FIELD%
  %NAMES_SECTION%
  %PASSWORD_SECTION%
  %SECURITY_SECTION%
  %REGISTRATION_SECTION%
<script type="application/json" id="settings-names">%NAMES_JSON%</script>
%SCRIPT_WORDS%
<script src="__SETTINGS_APP_JS__"></script>
</body></html>
HTML;

        $names = <<<'HTML'
  <div class="field">
    <label for="assistant">{{names.assistant}}</label>
    <input id="assistant" value="%ANAME_ATTR%" maxlength="24" autocomplete="off" spellcheck="false" placeholder="{{names.assistant-example}}">
  </div>
  <div class="field">
    <label for="user">{{names.user}}</label>
    <input id="user" value="%UNAME_ATTR%" maxlength="24" autocomplete="off" spellcheck="false" placeholder="{{names.user-example}}">
  </div>
  <div class="actions"><button id="save">{{save}}</button><span class="hint" id="hint"></span></div>
  <div class="note">{{names.say-it}}</div>
HTML;
        $html = $words->fill(str_replace('%NAMES_SECTION%', $staff ? $names : '', $html), self::TEXTS, [
            '%LANG%' => $words->lang(),
            '%ANAME_ATTR%' => OsWords::escaped($prefs['assistant_name']),
            '%UNAME_ATTR%' => OsWords::escaped($prefs['user_name']),
            '%NAMES_JSON%' => $json($staff ? ['assistant' => $prefs['assistant_name'], 'user' => $prefs['user_name']] : []),
            '%SCRIPT_WORDS%' => OsAppHead::words($words, self::SCRIPT_TEXTS),
            '%NOTICE%' => $notice,
            '%LANGUAGE_FIELD%' => $languageField,
            '%PASSWORD_SECTION%' => $passwordSection,
            '%REGISTRATION_SECTION%' => $registrationSection,
            '%SECURITY_SECTION%' => $securitySection,
            '__APP_HEAD__' => OsAppHead::html(),
            '__SETTINGS_APP_JS__' => AssetManager::getUrl('js/settings-app.js', 'os'),
        ]);

        return $resource
            ->setContent(CspNonce::stamp($html))
            ->setHeader('Content-Type', 'text/html; charset=utf-8')
            // The account's sessions and security activity: never kept by the browser, so a back
            // button after signing out shows nothing of them (review, os#60).
            ->setHeader('Cache-Control', 'no-store');
    }

    /** What the console speaks to this person; no field where there is one language only. */
    private function languageField(OsWords $words): string
    {
        $languages = OsLanguages::available();
        $spoken = OsLanguages::listed($this->prefs->locale())
            ?? array_find($languages, static fn (string $language): bool => OsPreferences::canonicalLanguage($language) === $words->lang());
        if ($spoken === null) {
            // Set for the install, not offered by the site: listed, or the field would show another as chosen.
            $languages[] = $spoken = $words->lang();
        }
        if (count($languages) < 2) {
            return '';
        }
        $options = '';
        foreach ($languages as $language) {
            $options .= '<option value="' . OsWords::escaped($language) . '"' . ($language === $spoken ? ' selected' : '') . '>' . OsWords::escaped(mb_ucfirst(OsLanguages::name($language))) . '</option>';
        }

        return $words->fill(self::LANGUAGE_FIELD, self::TEXTS, ['%OPTIONS%' => $options]);
    }

    /**
     * Whether strangers may make their own account here: the site's owner or
     * admin decides, an editor and a member are not shown it.
     */
    private function registrationSection(?UserRole $role, OsWords $words): string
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

        return $this->productNameField($words) . $this->homeAppField($words) . $this->siteSkinField($words) . $words->fill(self::REGISTRATION_SECTION, self::TEXTS, [
            '%CHECKED%' => $opened ? ' checked' : '',
            '%WHY%' => $why === null ? '' : $words->html($opened ? 'os.settings.script.registration-opened-in-vain' : 'os.settings.registration.cannot-open', ['why' => $why]),
        ]);
    }

    /**
     * The site's product name (tk-osbase-product-branding): what the shell's title, the sign-in
     * page and the account mails say. Owner or admin only, like registration beside it.
     */
    private function productNameField(OsWords $words): string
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

        return $words->fill(self::PRODUCT_NAME_SECTION, self::TEXTS, [
            '%VALUE%' => OsWords::escaped($current ?? ''),
            '%MAX%' => (string) ProductName::MAX,
            '%PLACEHOLDER%' => OsWords::escaped($default !== '' ? $default : 'Semitexa OS'),
            '%DISABLED%' => $current === null ? ' disabled' : '',
            '%HINT_CLASS%' => $current === null ? 'hint err' : 'hint',
            '%HINT%' => $words->html('os.settings.product.' . ($current === null ? 'unread' : 'hint')),
        ]);
    }

    /**
     * The app the site opens on arrival (tk-osbase-product-branding): chosen from the apps
     * this owner or admin can open, and opened for each person whose own list holds it.
     */
    private function homeAppField(OsWords $words): string
    {
        if (!isset($this->homeApp, $this->uiApps)) {
            return '';
        }
        $chosen = $this->homeApp->chosen();
        $apps = $this->uiApps->titled(isset($this->session) ? $this->session : null);
        $option = static fn (string $app, string $title): string => '<option value="' . OsWords::escaped($app) . '"' . ($app === $chosen ? ' selected' : '') . '>' . $title . '</option>';
        $options = $option('', $words->html('os.settings.home.none'));
        foreach ($apps as $app => $title) {
            $options .= $option($app, OsWords::escaped($title));
        }
        if ($chosen !== '' && !isset($apps[$chosen])) {
            $options .= $option($chosen, $words->html('os.settings.home.missing', ['app' => $chosen]));
        }

        return $words->fill(self::HOME_APP_SECTION, self::TEXTS, ['%OPTIONS%' => $options]);
    }

    /**
     * The site's look (tk-osbase-product-branding): the owner or admin shares their own skin as
     * what everyone sees until they pick one of their own, or clears it.
     */
    private function siteSkinField(OsWords $words): string
    {
        if (!isset($this->skin)) {
            return '';
        }
        $label = $this->skin->siteDefaultLabel();

        return $words->fill(self::SITE_SKIN_SECTION, self::TEXTS, [
            '%NOW%' => OsWords::escaped($label ?? $words->say('os.settings.script.default-look')),
            '%CLEAR_HIDDEN%' => $label === null ? ' hidden' : '',
        ]);
    }

    /**
     * The account's live sessions, this one marked, each with an End button, and its recent
     * security events. Only this account's (the registry and the journal read by its id), and
     * never a session's handle or cookie: a row is named by the random id its list gives it.
     */
    private function securitySection(PlatformUser $user, OsWords $words): string
    {
        $html = (isset($this->ways) ? $this->ways->html($user, $words, $this->whatCameOfIt()) : '')
            . $this->connectedSection($user, $words) . $this->tokensSection($user, $words);
        if (isset($this->signIns)) {
            try {
                $list = $this->signIns->list($user, (string) $this->admins->signInHandle(isset($this->session) ? $this->session : null), OsAdminSession::lifetimeSeconds(), new \DateTimeImmutable());
                $rows = array_map(fn (SignIn $s): string => $this->sessionRow($s, $words), $list);
                $others = count(array_filter($list, static fn (SignIn $s): bool => !$s->current));
                $html .= self::heading('sessions', $words) . '<ul class="rows" id="sessions">' . implode('', $rows) . '</ul>'
                    . '<div class="actions">'
                    . ($others > 0 ? '<button id="end-others" class="quiet" type="button">' . $words->html('os.settings.sessions.end-others') . '</button>' : '')
                    . '<span class="hint" id="sessions-hint"></span></div>';
            } catch (\Throwable $e) {
                FallbackErrorLogger::log('Settings could not list the account\'s sessions', ['error' => $e->getMessage()]);
                $html .= self::unread('sessions', $words);
            }
        }
        if (isset($this->journal)) {
            try {
                $events = array_map(fn (SecurityEvent $e): string => $this->eventRow($e, $words), $this->journal->of($user->getId(), 30));
                $html .= self::heading('activity', $words)
                    . ($events === [] ? '<div class="hint">' . $words->html('os.settings.activity.none') . '</div>' : '<ul class="rows" id="security-activity">' . implode('', $events) . '</ul>');
            } catch (\Throwable $e) {
                FallbackErrorLogger::log('Settings could not read the account\'s security journal', ['error' => $e->getMessage()]);
                $html .= self::unread('activity', $words);
            }
        }

        return $html;
    }

    /** The title of a section, by its name in the packs. */
    private static function heading(string $section, OsWords $words): string
    {
        return '<h3>' . $words->html(self::TEXTS . $section . '.title') . '</h3>';
    }

    /** Of adding a way to sign in, once: {@see OsExternalSignInPages::SAID}. */
    private function whatCameOfIt(): string
    {
        $said = isset($this->session) ? $this->session->getFlash(OsExternalSignInPages::SAID) : null;

        return is_string($said) ? $said : '';
    }

    /** A section whose records could not be read just now. */
    private static function unread(string $section, OsWords $words): string
    {
        return self::heading($section, $words) . '<div class="hint err">' . $words->html(self::TEXTS . $section . '.unread') . '</div>';
    }

    /**
     * The applications the account let work as itself; nothing at all while there are none.
     */
    private function connectedSection(PlatformUser $user, OsWords $words): string
    {
        if (!isset($this->connected)) {
            return '';
        }
        try {
            $rows = array_map(fn (OAuthGrant $g): string => $this->connectedRow($g, $words), $this->connected->of($user));
        } catch (\Throwable $e) {
            FallbackErrorLogger::log('Settings could not list the account\'s connected applications', ['error' => $e->getMessage()]);

            return self::unread('connected', $words);
        }

        return $rows === [] ? '' : self::heading('connected', $words)
            . '<div class="note tight">' . $words->html('os.settings.connected.note') . '</div>'
            . '<ul class="rows" id="connected">' . implode('', $rows) . '</ul>';
    }

    private function connectedRow(OAuthGrant $grant, OsWords $words): string
    {
        // Written when the application renews its access, about once an hour of work; a request does not
        // write it. So it is called a renewal, and its absence says nothing.
        $renewed = $grant->getLastUsedAt();
        $when = $words->say('os.settings.connected.since', ['at' => $words->when($grant->getCreatedAt())])
            . ($renewed === null ? '' : ' · ' . $words->say('os.settings.connected.renewed', ['at' => $words->when($renewed)]));

        return self::row($grant->getClientName(), $when, '<button class="quiet end-connection" type="button" data-connection="' . OsWords::escaped($grant->getId()) . '">' . $words->html('os.settings.connected.end') . '</button>');
    }

    /**
     * The account's personal access tokens for its own agent, and a form for a new one; the
     * secret itself is answered once by POST /os/tokens and never rendered here.
     */
    private function tokensSection(PlatformUser $user, OsWords $words, ?UserAct $act = null): string
    {
        if (!isset($this->tokens)) {
            return '';
        }
        $made = OsPersonalTokens::areMadeInSettings();
        try {
            $held = $this->tokens->of($user, $act);
            // Switched off, the section is gone; a token that still works stays in sight, to revoke.
            $held = $made ? $held : array_values(array_filter($held, static fn (MachineCredential $c): bool => OsPersonalTokens::works($user, $c)));
            $rows = array_map(fn (MachineCredential $c): string => $this->tokenRow($user, $c, $words), $held);
        } catch (\Throwable $e) {
            FallbackErrorLogger::log('Settings could not list the account\'s access tokens', ['error' => $e->getMessage()]);

            return self::unread('tokens', $words);
        }

        $list = $rows === [] ? '' : '<ul class="rows" id="tokens">' . implode('', $rows) . '</ul>';
        if (!$made || !$this->tokens->offered($user)) {
            // Without MCP (or for an Owner) tokens already held are still listed, to revoke.
            return $list === '' ? '' : self::heading('tokens', $words) . $list;
        }

        return self::heading('tokens', $words)
            . '<div class="note tight">' . $words->html('os.settings.tokens.' . ($act === null ? 'note' : 'note-as-user')) . ' '
            . $words->html('os.settings.tokens.how', markup: ['header' => '<code>Authorization: Bearer …</code>', 'address' => '<code class="mcp-url">/mcp</code>']) . '</div>'
            . $list
            . $words->fill(self::TOKEN_FORM, self::TEXTS, ['%DAYS_FIELD%' => $act === null ? '' : self::daysField($words)]);
    }

    private static function daysField(OsWords $words): string
    {
        $options = array_map(static fn (int $days): string => '<option value="' . $days . '">' . $words->html('os.settings.tokens.days', ['days' => $days]) . '</option>', ActingAsUser::AGENT_DAYS);

        return '<div class="field"><label for="token-days">' . $words->html('os.settings.tokens.works-for') . '</label><select id="token-days">' . implode('', $options) . '</select></div>';
    }

    private function tokenRow(PlatformUser $user, MachineCredential $token, OsWords $words): string
    {
        $used = $token->getLastUsedAt();
        $when = $words->say('os.settings.tokens.created', ['at' => $words->when($token->getCreatedAt())])
            . ' · ' . ($used === null ? $words->say('os.settings.tokens.never-used') : $words->say('os.settings.tokens.last-used', ['at' => $words->when($used)]));
        $ends = $token->getExpiresAt();
        if ($ends !== null) {
            $when .= ' · ' . $words->say('os.settings.tokens.until', ['at' => $words->when($ends)]);
        }
        $action = !OsPersonalTokens::works($user, $token)
            ? '<span class="tag off">' . $words->html($token->isExpired() && !$token->isRevoked() ? 'os.settings.tokens.expired' : 'os.settings.script.revoked') . '</span>'
            : '<button class="quiet revoke-token" type="button" data-token="' . OsWords::escaped($token->getId()) . '">' . $words->html('os.settings.tokens.revoke') . '</button>';

        return self::row($token->getClientName(), $when, $action);
    }

    private function sessionRow(SignIn $signIn, OsWords $words): string
    {
        $action = $signIn->current
            ? '<span class="tag">' . $words->html('os.settings.sessions.this') . '</span>'
            : '<button class="quiet end-session" type="button" data-session="' . OsWords::escaped($signIn->id) . '">' . $words->html('os.settings.sessions.end') . '</button>';
        $when = $words->say('os.settings.sessions.since', ['at' => $words->when($signIn->startedAt)])
            . ' · ' . $words->say('os.settings.sessions.last-seen', ['at' => $words->when($signIn->lastSeenAt)]);

        return self::row(OsClientLabel::said($signIn->client, $words), $when, $action);
    }

    private function eventRow(SecurityEvent $event, OsWords $words): string
    {
        // By value, so this file names no case newer than the released enum, and one added later
        // still reads as words, English ones, before the packs know it.
        $kind = 'os.settings.activity.' . $event->kind->value;
        $what = $words->say($kind, english: ucfirst(str_replace('_', ' ', $event->kind->value)));
        $did = $event->detail['did'] ?? null;
        if (is_string($did)) {
            $what = $words->say($kind . '.' . $did, english: $what);
        }
        $name = $event->detail['name'] ?? null;
        if (is_string($name) && $name !== '') {
            $what .= ': ' . $name;
        }
        // Who let an agent in, by name. Of a changed email `by` is an account id, which says nothing here.
        $by = $event->detail['by'] ?? null;
        if ($event->kind === SecurityEventKind::OwnerConnectedAgent && is_string($by) && $by !== '') {
            $what = $words->say('os.settings.activity.by', ['what' => $what, 'who' => $by]);
        }
        $count = $event->detail['sessions_ended'] ?? null;
        if (is_int($count) && $count > 0) {
            $what .= ' (' . $count . ')';
        }
        $where = $event->client === '' ? '' : ' · ' . OsClientLabel::said($event->client, $words);

        return self::row($what, $words->when($event->at) . $where);
    }

    /** One record of a list: what it is, when, and what can be done with it ($action, markup). */
    private static function row(string $what, string $when, string $action = ''): string
    {
        return '<li><span class="what">' . OsWords::escaped($what) . '<span class="when">' . OsWords::escaped($when) . '</span></span>' . $action . '</li>';
    }

    private const LANGUAGE_FIELD = <<<'HTML'
  <div class="field">
    <label for="language">{{language.label}}</label>
    <select id="language">%OPTIONS%</select>
    <div class="hint" id="language-hint">{{language.hint}}</div>
  </div>
HTML;

    private const TOKEN_FORM = <<<'HTML'
<form id="token-form">
    <div class="field"><label for="token-name">{{tokens.new}}</label><input id="token-name" maxlength="60" autocomplete="off" spellcheck="false" placeholder="{{tokens.new-example}}" required></div>
    %DAYS_FIELD%
    <div class="actions"><button id="create-token" type="submit">{{tokens.create}}</button><span class="hint" id="token-hint"></span></div>
  </form>
  <div class="notice" id="token-once" hidden>{{tokens.once}}</div>
HTML;

    private const PRODUCT_NAME_SECTION = <<<'HTML'
<h3>{{product.title}}</h3>
  <form id="product-name-form">
    <div class="field">
      <label for="product-name">{{product.name}}</label>
      <input id="product-name" maxlength="%MAX%" value="%VALUE%" placeholder="%PLACEHOLDER%"%DISABLED%>
    </div>
    <div class="actions"><button id="product-name-save" type="submit"%DISABLED%>{{save}}</button><span class="%HINT_CLASS%" id="product-name-hint">%HINT%</span></div>
  </form>
HTML;

    private const HOME_APP_SECTION = <<<'HTML'
  <div class="field">
    <label for="home-app">{{home.label}}</label>
    <select id="home-app">%OPTIONS%</select>
    <div class="hint" id="home-app-hint">{{home.hint}}</div>
  </div>
HTML;

    private const SITE_SKIN_SECTION = <<<'HTML'
  <div class="field">
    <label>{{look.label}}</label>
    <span id="site-skin-now">%NOW%</span>
    <div class="actions"><button type="button" id="site-skin-share">{{look.share}}</button><button type="button" id="site-skin-clear"%CLEAR_HIDDEN%>{{look.clear}}</button><span class="hint" id="site-skin-hint">{{look.hint}}</span></div>
  </div>
HTML;

    private const REGISTRATION_SECTION = <<<'HTML'
<h3>{{registration.title}}</h3>
  <label class="check" for="registration-open"><input id="registration-open" type="checkbox"%CHECKED%> {{registration.open}}</label>
  <div class="hint" id="registration-hint">%WHY%</div>
HTML;

    private const PASSWORD_SECTION = <<<'HTML'
<h3>{{password.title}}</h3>
  <form id="password-form" data-must-change="%MUST_CHANGE%">
    <div class="field">
      <label for="current-password">{{password.current}}</label>
      <input id="current-password" type="password" autocomplete="current-password" required>
    </div>
    <div class="field">
      <label for="new-password">{{password.new}}</label>
      <input id="new-password" type="password" autocomplete="new-password" required>
    </div>
    <div class="field">
      <label for="repeat-password">{{password.repeat}}</label>
      <input id="repeat-password" type="password" autocomplete="new-password" required>
    </div>
    <div class="actions"><button id="change-password" type="submit">{{password.change}}</button><span class="hint" id="password-hint"></span></div>
  </form>
HTML;
}
