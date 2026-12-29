<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Service;

use Semitexa\Api\Application\Service\OAuth\OAuthAuthorizationCodes;
use Semitexa\Api\Application\Service\OAuth\OAuthAuthorizeError;
use Semitexa\Api\Application\Service\OAuth\OAuthAuthorizeRequest;
use Semitexa\Api\Application\Service\OAuth\OAuthAuthorizeRequestValidator;
use Semitexa\Api\Application\Service\OAuth\OAuthClientMetadata;
use Semitexa\Api\Application\Service\OAuth\OAuthIssuer;
use Semitexa\Core\Attribute\AsService;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Log\FallbackErrorLogger;
use Semitexa\Core\Request;
use Semitexa\Core\Session\SessionInterface;
use Semitexa\Core\Tenant\TenantContextAccess;
use Semitexa\Core\Tenant\TenantContextStoreInterface;
use Semitexa\Os\Application\Payload\Request\AgentAnswerPayload;
use Semitexa\Os\Application\Payload\Session\OsAgentRequestSegment;
use Semitexa\Platform\User\Auth\UserPrincipal;

/**
 * An application asks to work as the person at this desktop, and they answer in a dialog
 * (OAuth 2.1 authorization, consent included). The request is checked when it comes and again
 * when it is answered, and waits in the session in between. It is always asked: an answer given
 * before is no answer to this request.
 */
#[AsService]
final class OsAgentConnection
{
    /** How long a request waits: time enough to sign in. */
    public const int WAITS_SECONDS = 600;

    /** What a connected application may reach: the MCP endpoint, nothing else. */
    private const string RESOURCE_PATH = '/mcp';

    /** All an authorization request consists of; anything else sent is not kept. */
    private const array PARAMETERS = ['response_type', 'client_id', 'redirect_uri', 'state', 'code_challenge', 'code_challenge_method', 'resource', 'scope'];

    private const string GONE = 'os.agent.refused.gone';

    private const string FAILED = 'os.agent.refused.failed';

    /** The check refused it: what it said goes with it. */
    private const string INVALID = 'os.agent.refused.request';

    private const string OTHER_SITE = 'os.agent.why-not.other-site';

    private const string CHANGED = 'os.agent.why-not.changed';

    #[InjectAsReadonly]
    protected OAuthAuthorizeRequestValidator $validator;

    #[InjectAsReadonly]
    protected OAuthAuthorizationCodes $codes;

    #[InjectAsReadonly]
    protected OsPersonalTokens $tokens;

    #[InjectAsReadonly]
    protected OsConsoleAccess $access;

    #[InjectAsReadonly]
    protected OsAuthPolicy $policy;

    /** The site the request is for; absent without tenancy. */
    #[InjectAsReadonly(optional: true)]
    protected TenantContextStoreInterface $tenants;

    /** Who this site is to an application; null when it takes none here. Asked of the store the project binds, as the metadata is. */
    public function issuer(Request $request): ?string
    {
        return OAuthIssuer::for($request, $this->site());
    }

    /**
     * Takes the request in: the client's address to go to when it is refused there, null when the
     * desktop has something to ask or to say.
     *
     * @param string $sent the query as it came: parsed, a parameter given twice is its last value only
     */
    public function ask(SessionInterface $session, string $issuer, string $sent, \DateTimeImmutable $now): ?string
    {
        if (self::repeats($sent)) {
            // RFC 6749 §3.1. Said here whoever it is from: which of two clients would be told?
            $this->refuse($session, 'os.agent.refused.twice');

            return null;
        }
        parse_str($sent, $query);
        $query = array_intersect_key($query, array_flip(self::PARAMETERS));
        try {
            $this->validator->validate($query, $this->site(), $issuer . self::RESOURCE_PATH);
        } catch (OAuthAuthorizeError $e) {
            // Anyone may register an application here, so sending a browser on to one nobody has
            // agreed to would make this site a redirector for whoever writes the link (RFC 9700
            // §4.11.2). Only the connectors whose addresses are known are told directly.
            if ($e->redirectTo?->client->isVerified() === true) {
                return $e->redirectUrl($issuer);
            }
            $this->refuse($session, self::INVALID, $e->getMessage());

            return null;
        }
        $segment = $session->getPayload(OsAgentRequestSegment::class);
        $segment->setId(bin2hex(random_bytes(16)));
        $segment->setQuery(json_encode($query, JSON_THROW_ON_ERROR));
        $segment->setAskedAt($now->getTimestamp());
        $segment->setRefusal('');
        $session->setPayload($segment);

        return null;
    }

    /**
     * What the desktop shows in its dialog; null when nothing waits. A refusal is said once, and so
     * is why this person cannot say yes: the request is over then, and they are free to go and
     * change what stands in the way. Where another account could say it, the request stays until
     * they sign in with one, go back or close the dialog ({@see AgentAnswerPayload}).
     *
     * @return array{refusal: string}|array{refusal: '', id: string, client: string, verified: bool, goesTo: string, account: string, whyNot: ?string, another: bool, back: ?string, told: bool}|null
     */
    public function dialog(SessionInterface $session, ?string $issuer, ?UserPrincipal $principal, \DateTimeImmutable $now, OsWords $words = new OsWords()): ?array
    {
        $segment = $session->getPayload(OsAgentRequestSegment::class);
        if ($segment->getRefusal() !== '') {
            $this->forget($session);

            return ['refusal' => $words->say($segment->getRefusal(), ['detail' => $segment->getDetail()])];
        }
        if ($segment->getQuery() === '') {
            return null;
        }
        try {
            $request = $issuer === null ? null : $this->waiting($segment, $issuer, $now);
        } catch (OAuthAuthorizeError $e) {
            $this->forget($session);

            return ['refusal' => $words->say(self::INVALID, ['detail' => $e->getMessage()])];
        }
        if ($request === null) {
            // Too late to ask, and nobody is waiting for a word about it.
            $this->forget($session);

            return null;
        }

        $id = $segment->getId();
        $whyNot = $this->whyNot($principal, $request);
        $another = $this->anotherAccountHelps($whyNot);
        if ($whyNot !== null && !$another) {
            $this->forget($session);
        }

        return [
            'refusal' => '',
            'id' => $id,
            'client' => $request->client->getClientName() ?? '',
            'verified' => $request->client->isVerified(),
            'goesTo' => $request->redirectHost(),
            'account' => $principal?->user->getEmail() ?? '',
            'whyNot' => $whyNot === null ? null : $words->say($whyNot),
            'another' => $another,
            // A link leaves the request behind it, so where that one still waits the way back is an answer.
            'back' => $whyNot === null || $another ? null : self::toldOfRefusal($whyNot, $request, $issuer),
            'told' => self::isKnown($request),
        ];
    }

    /**
     * The request, for the account the person signs in with next: a sign-out ends what waits, and this is put in its
     * place after it. Null when there is nothing to carry over: it is not the request asked about or its time is up,
     * which the desktop then says, or another account would change nothing. Its time goes on from when the application
     * asked, and what was open for the account before answers it no more.
     */
    public function forAnotherAccount(SessionInterface $session, ?string $issuer, ?UserPrincipal $principal, string $id, \DateTimeImmutable $now): ?OsAgentRequestSegment
    {
        $segment = $this->askedAbout($session, $issuer, $id);
        if ($segment === null || $issuer === null) {
            return null;
        }
        try {
            $request = $this->waiting($segment, $issuer, $now);
        } catch (OAuthAuthorizeError) {
            // The desktop says what is wrong with it.
            return null;
        }
        if ($request === null) {
            $this->refuse($session, self::GONE);
        }
        if ($request === null || !$this->anotherAccountHelps($this->whyNot($principal, $request))) {
            return null;
        }
        $carried = new OsAgentRequestSegment();
        $carried->setId(bin2hex(random_bytes(16)));
        $carried->setQuery($segment->getQuery());
        $carried->setAskedAt($segment->getAskedAt());

        return $carried;
    }

    /**
     * Carries the answer out: the client's address to go to, with the code or the refusal; null
     * when there is nothing to answer any more, which the desktop then says, and when an application
     * nobody knows was refused.
     */
    public function answer(SessionInterface $session, ?string $issuer, ?UserPrincipal $principal, string $id, bool $allowed, \DateTimeImmutable $now): ?string
    {
        $segment = $this->askedAbout($session, $issuer, $id);
        if ($segment === null || $issuer === null) {
            return null;
        }
        try {
            $request = $this->waiting($segment, $issuer, $now);
            // Before the code is made: a later press of the button finds nothing to answer. Two at the
            // same moment make two codes for the same person, application and PKCE challenge.
            $this->forget($session);
            if ($request === null) {
                $this->refuse($session, self::GONE);

                return null;
            }
            $whyNot = $this->whyNot($principal, $request);
            if (!$allowed || $whyNot !== null || $principal === null) {
                return self::toldOfRefusal($whyNot, $request, $issuer);
            }
            try {
                $code = $this->codes->issue($request, $principal->user->getId(), $now);
                $still = $this->tokens->isStill($principal->user);
            } catch (OAuthAuthorizeError $e) {
                throw $e;
            } catch (\Throwable $e) {
                return $this->toldOfFailure($session, $request, $issuer, $e);
            }
            if (!$still) {
                // Nobody has seen the code, and nobody will: whoever said yes was let in with a password that is no more.
                // With one they have changed themselves they are still here to read it.
                if (!self::isKnown($request)) {
                    $this->refuse($session, self::CHANGED);
                }

                return self::toldOfRefusal(self::CHANGED, $request, $issuer);
            }
        } catch (OAuthAuthorizeError $e) {
            $this->refuse($session, self::INVALID, $e->getMessage());

            return null;
        }
        $answer = ['code' => $code] + ($request->state === null ? [] : ['state' => $request->state]) + ['iss' => $issuer];

        return $request->redirectUri . (str_contains($request->redirectUri, '?') ? '&' : '?') . http_build_query($answer, '', '&', PHP_QUERY_RFC3986);
    }

    /** The dialog was closed: nothing waits any more, and nobody is told. A request that came since stays. */
    public function close(SessionInterface $session, string $id): void
    {
        if ($id !== '' && hash_equals($session->getPayload(OsAgentRequestSegment::class)->getId(), $id)) {
            $this->forget($session);
        }
    }

    /**
     * The address that tells the application it was refused. Null for one nobody knows: its site is
     * no place to send a person who said no to it, or who may not say yes. It gets no callback at
     * all, as after a window that was closed, and must let its own request run out.
     */
    private static function toldOfRefusal(?string $why, OAuthAuthorizeRequest $request, string $issuer): ?string
    {
        return self::isKnown($request) ? self::denied($why, $request)->redirectUrl($issuer) : null;
    }

    /** The request waits no more, so its answer is that it failed here; one that is told nothing leaves that to the desktop. */
    private function toldOfFailure(SessionInterface $session, OAuthAuthorizeRequest $request, string $issuer, \Throwable $why): ?string
    {
        FallbackErrorLogger::log('An application was not connected: its code could not be made, or the account not be read after it', ['error' => $why->getMessage(), 'exception' => $why::class]);
        if (self::isKnown($request)) {
            return OAuthAuthorizeError::toClient('server_error', OsWords::shippedEnglish(self::FAILED), $request)->redirectUrl($issuer);
        }
        $this->refuse($session, self::FAILED);

        return null;
    }

    /** A connector whose address is known, or a program on the person's own computer. Anyone else may register here. */
    private static function isKnown(OAuthAuthorizeRequest $request): bool
    {
        return $request->client->isVerified()
            || in_array(strtolower((string) parse_url($request->redirectUri, PHP_URL_HOST)), OAuthClientMetadata::LOOPBACK_HOSTS, true);
    }

    /** What the application is told, in English whatever the person reads: RFC 6749 §4.1.2.1 allows ASCII only. */
    private static function denied(?string $whyNot, OAuthAuthorizeRequest $request): OAuthAuthorizeError
    {
        return OAuthAuthorizeError::toClient('access_denied', $whyNot === null ? 'The person did not allow the connection.' : OsWords::shippedEnglish($whyNot), $request);
    }

    /** Why this person cannot let an application work as them, as the key of the text; null when they can. */
    private function whyNot(?UserPrincipal $principal, OAuthAuthorizeRequest $request): ?string
    {
        return match (true) {
            $principal === null => 'os.agent.why-not.no-account',
            // It would go on in the user's name after the owner has left.
            $principal->act !== null => 'os.agent.why-not.acting',
            // Before what the account itself lacks: neither a new password nor another account would help here.
            !$this->tokens->offeredOn($request->tenantId) => 'os.agent.why-not.turned-off',
            $principal->user->isPasswordIssuedByOperator() => 'os.agent.why-not.issued-password',
            $principal->user->getTenantId() === '' || $principal->user->getTenantId() !== $request->tenantId => self::OTHER_SITE,
            isset($this->access) && !$this->access->opens(AgentAnswerPayload::class) => 'os.agent.why-not.not-allowed',
            default => null,
        };
    }

    /** What waits, when it is the request with this $id. One that came since stays; where none does, the desktop says so. */
    private function askedAbout(SessionInterface $session, ?string $issuer, string $id): ?OsAgentRequestSegment
    {
        $segment = $session->getPayload(OsAgentRequestSegment::class);
        if ($issuer !== null && $id !== '' && hash_equals($segment->getId(), $id)) {
            return $segment;
        }
        if ($segment->getQuery() === '') {
            $this->refuse($session, self::GONE);
        }

        return null;
    }

    /**
     * Whether another account could say yes here: the request waits on then, for the person to sign in with one. The
     * app's root site has none of its own, only owners sign in there ({@see SiteAccess}). A browser that is not asked to
     * sign in has no page to do it on.
     */
    private function anotherAccountHelps(?string $whyNot): bool
    {
        $site = isset($this->tenants) ? $this->tenants->tryGet() : null;

        return $whyNot === self::OTHER_SITE
            && ($site === null || !TenantContextAccess::isDefault($site))
            && (!isset($this->policy) || $this->policy->isRequired());
    }

    /** @throws OAuthAuthorizeError it no longer holds: its client is gone, or the site's address changed */
    private function waiting(OsAgentRequestSegment $segment, string $issuer, \DateTimeImmutable $now): ?OAuthAuthorizeRequest
    {
        $query = json_decode($segment->getQuery(), true);
        $age = $now->getTimestamp() - $segment->getAskedAt();
        if (!is_array($query) || $age < 0 || $age > self::WAITS_SECONDS) {
            return null;
        }

        return $this->validator->validate($query, $this->site(), $issuer . self::RESOURCE_PATH);
    }

    /** Whether a parameter of the request is given more than once, however its name is written. */
    private static function repeats(string $sent): bool
    {
        $names = [];
        foreach (explode('&', $sent) as $pair) {
            // As parse_str() names it: `state[]` is state, and so is one encoded or led by a space.
            parse_str($pair, $one);
            $names = [...$names, ...array_intersect(array_keys($one), self::PARAMETERS)];
        }

        return count($names) !== count(array_unique($names));
    }

    private function refuse(SessionInterface $session, string $why, string $detail = ''): void
    {
        $segment = new OsAgentRequestSegment();
        $segment->setRefusal($why);
        $segment->setDetail($detail);
        $session->setPayload($segment);
    }

    private function forget(SessionInterface $session): void
    {
        $session->setPayload(new OsAgentRequestSegment());
    }

    private function site(): string
    {
        return TenantContextAccess::tenantIdOrDefault(isset($this->tenants) ? $this->tenants->tryGet() : null);
    }
}
