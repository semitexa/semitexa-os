<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Service;

use Semitexa\Core\Attribute\AsService;
use Semitexa\Core\Attribute\Config;
use Semitexa\Core\Attribute\ExecutionScoped;
use Semitexa\Core\Attribute\InjectAsMutable;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Request;
use Semitexa\Core\Tenant\TenantContextAccess;
use Semitexa\Core\Tenant\TenantContextStoreInterface;
use Semitexa\Platform\Settings\Domain\Contract\SettingsStoreInterface;
use Semitexa\Platform\User\Application\Service\SignUpService;

/**
 * Whether people may make their own member account on this site
 * (tk-osbase-self-registration). Closed unless the site opens it.
 *
 * Open only where all of these hold: the site opened it (a site-wide setting,
 * set by its owner or admin), a mailer is configured (no link reaches anyone
 * otherwise), the request is for a site of its own, not the default one (a
 * member belongs to one site, and the default host signs no member in), and
 * the mailed link comes back to this host.
 *
 * The built-in mailer builds every link from one setting,
 * PLATFORM_USER_VERIFY_URL, for the whole install. Opened on a second site,
 * that site's people would get a link to the first one: a 404 there when it
 * is closed, an account confirmed on the wrong site when it is open (Fable,
 * review of the first cut). So only the site the link points at opens; a link
 * per site is tk-signup-link-per-site.
 *
 * Mutable: it reads the request's host (execution-scoped).
 */
#[AsService]
#[ExecutionScoped]
class OsRegistration
{
    private const MODULE = 'os';
    private const KEY = 'registration.open';

    /** Where the console's texts keep the reasons. */
    private const string WHY = 'os.settings.registration.why.';

    #[Config(env: 'SEMITEXA_OS_SIGNUP_PATH', default: '/os/signup')]
    protected string $signUpPath = '/os/signup';

    #[Config(env: 'SEMITEXA_OS_SIGNUP_CONFIRM_PATH', default: '/os/signup/confirm')]
    protected string $confirmPath = '/os/signup/confirm';

    /** The page the built-in mailer's links open; its host is the one site that can open registration. */
    #[Config(env: 'PLATFORM_USER_VERIFY_URL', default: '')]
    protected string $verifyUrl = '';

    /** Unset where it is built by hand without one: then no host is known and nothing opens. */
    #[InjectAsMutable]
    protected Request $request;

    #[InjectAsReadonly]
    protected SettingsStoreInterface $settings;

    #[InjectAsReadonly]
    protected SignUpService $signUp;

    /** The site the request is for; absent without tenancy. */
    #[InjectAsReadonly(optional: true)]
    protected TenantContextStoreInterface $tenants;

    public function isOpen(): bool
    {
        return $this->openedBySite() && $this->whyClosed() === null;
    }

    public function signUpPath(): string
    {
        return $this->signUpPath;
    }

    public function confirmPath(): string
    {
        return $this->confirmPath;
    }

    /** The sign-up page's path while registration is open here, null otherwise. */
    public function linkFromSignIn(): ?string
    {
        try {
            return $this->isOpen() ? $this->signUpPath : null;
        } catch (\Throwable) {
            return null; // a sign-in page never fails over its sign-up link
        }
    }

    public function openedBySite(): bool
    {
        return $this->settings->get(self::MODULE, self::KEY) === '1';
    }

    /**
     * Why registration cannot open here, in the console's language, or null when it can.
     */
    public function whyClosed(): ?string
    {
        $why = match (true) {
            !$this->signUp->isAvailable() => ['no-mailer', []],
            $this->site() === null => ['default-site', []],
            !$this->linkComesBackHere() => ['other-site', ['linked' => (string) $this->linkHost(), 'here' => $this->host() === '' ? '—' : $this->host()]],
            default => self::linkFault($this->verifyUrl, $this->confirmPath),
        };

        return $why === null ? null : OsWords::ofConsole()->say(self::WHY . $why[0], $why[1]);
    }

    /** What is wrong with the mailed link itself, if anything; in English, as the doctor says all else. */
    public static function linkProblem(string $verifyUrl, string $confirmPath): ?string
    {
        $why = self::linkFault($verifyUrl, $confirmPath);

        return $why === null ? null : new OsWords()->say(self::WHY . $why[0], $why[1]);
    }

    /**
     * Review, os#58: the mailed link carries the way to set a password, so
     * plain http only on a local development host; and it has to open this
     * package's confirmation page, or every mail sent would land on a 404 no
     * later fix can reach. A project's own mailer (no URL) is its own business.
     *
     * @return array{string, array<string, string>}|null the reason's key and what it names
     */
    private static function linkFault(string $verifyUrl, string $confirmPath): ?array
    {
        $host = parse_url($verifyUrl, PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            return null;
        }
        $host = strtolower($host);
        $scheme = strtolower((string) parse_url($verifyUrl, PHP_URL_SCHEME));
        $local = in_array($host, ['localhost', '127.0.0.1', '[::1]'], true)
            || str_ends_with($host, '.test') || str_ends_with($host, '.localhost');
        if ($scheme !== 'https' && !$local) {
            return ['not-https', ['scheme' => $scheme === '' ? 'http' : $scheme, 'host' => $host]];
        }
        // Exactly: the router matches a literal path, so /confirm/ never reaches /confirm (review, os#58).
        $path = (string) parse_url($verifyUrl, PHP_URL_PATH);
        if ($path !== $confirmPath) {
            return ['other-path', ['opened' => $path === '' ? '/' : $path, 'confirms' => $confirmPath]];
        }
        // In the query, where the page reads it, after the mailer's substitution: a browser never
        // sends a #fragment, and an encoded %7Btoken%7D is no placeholder the mailer fills (review, os#58).
        // Two probes: a literal token=probe in the URL round-trips one, never both.
        foreach (['probe-token-1', 'probe-token-2'] as $probe) {
            parse_str((string) parse_url(str_replace('{token}', $probe, $verifyUrl), PHP_URL_QUERY), $query);
            if (($query['token'] ?? null) !== $probe) {
                return ['no-token', []];
            }
        }

        return null;
    }

    /**
     * Open or close it for this site. Opening is refused while it could not
     * work; closing always works.
     *
     * @throws \DomainException when opening is refused, with the reason in words for the person
     */
    public function setOpen(bool $open): void
    {
        if ($open && ($why = $this->whyClosed()) !== null) {
            throw new \DomainException(OsWords::ofConsole()->say('os.settings.registration.refused', ['why' => $why]));
        }
        $this->settings->set(self::MODULE, self::KEY, $open ? '1' : '0');
    }

    /** The host the mailed links open, lower case; null when the URL names none (a project's own mailer). */
    public function linkHost(): ?string
    {
        $host = parse_url($this->verifyUrl, PHP_URL_HOST);

        return is_string($host) && $host !== '' ? strtolower($host) : null;
    }

    /**
     * Whether the mailed links are plain http: only a local development host opens registration with
     * such ones. A project's own mailer, whose links nobody here knows, counts as https.
     */
    public function isLinkPlainHttp(): bool
    {
        return strtolower((string) parse_url($this->verifyUrl, PHP_URL_SCHEME)) === 'http';
    }

    private function linkComesBackHere(): bool
    {
        $link = $this->linkHost();

        return $link === null || ($this->host() !== '' && $link === $this->host());
    }

    private function host(): string
    {
        return isset($this->request) ? strtolower($this->request->getHost()) : '';
    }

    /** The site's id, or null for the default site and installs without tenancy. */
    public function site(): ?string
    {
        $context = isset($this->tenants) ? $this->tenants->tryGet() : null;
        if ($context === null || TenantContextAccess::isDefault($context)) {
            return null;
        }
        $id = TenantContextAccess::tenantId($context);

        return $id === null || $id === '' ? null : $id;
    }
}
