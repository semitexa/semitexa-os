<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Service;

use Semitexa\Core\Cookie\CookieJarInterface;

/**
 * The browser a person signs up in, known again when the mailed link is opened in it: a secret in a cookie
 * of its own, which the link is bound to (SignUpService::register()). Whoever shows it typed the password of
 * that sign-up, so they are not asked for it again; the link without it is not enough.
 *
 * Not in the session: that one ends and changes its id, and its cookie may be shared with other hosts.
 * `__Host-` keeps the secret to this host: a browser takes such a cookie only over https, from the host
 * itself and for the whole of it, so a site next door (a subdomain, another customer's) can neither read nor
 * plant one. Plain http is for a local development host only ({@see OsRegistration::isLinkPlainHttp()}).
 */
final readonly class OsSignUpBrowser
{
    public const string COOKIE = '__Host-os-signup';
    public const string COOKIE_PLAIN_HTTP = 'os-signup';

    private string $cookie;

    public function __construct(private CookieJarInterface $cookies, private bool $plainHttp)
    {
        $this->cookie = $plainHttp ? self::COOKIE_PLAIN_HTTP : self::COOKIE;
    }

    /** New for each sign-up: one that became known opens no later link. */
    public static function newSecret(): string
    {
        return bin2hex(random_bytes(32));
    }

    public function remember(#[\SensitiveParameter] string $secret, int $seconds): void
    {
        $options = ['path' => '/', 'maxAge' => $seconds, 'httpOnly' => true, 'sameSite' => 'lax'];
        $this->cookies->set($this->cookie, $secret, $this->plainHttp ? $options : $options + ['secure' => true]);
    }

    /** The secret this browser shows, '' when it has none. */
    public function secret(): string
    {
        return $this->cookies->get($this->cookie) ?? '';
    }

    /** Written empty rather than removed: a browser ignores a `__Host-` cookie's end unless it says Secure. */
    public function forget(): void
    {
        if ($this->cookies->has($this->cookie)) {
            $this->remember('', 0);
        }
    }
}
