<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Service;

use Semitexa\Auth\Application\Service\ExternalSignIn;
use Semitexa\Auth\Domain\Contract\ExternalSignInProviderInterface;
use Semitexa\Core\Attribute\AsService;
use Semitexa\Core\Attribute\Config;
use Semitexa\Core\Attribute\ExecutionScoped;
use Semitexa\Core\Attribute\InjectAsMutable;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Http\RedirectTarget;
use Semitexa\Core\Request;

/**
 * Signing in to the console through an outside provider: which ones it offers here, and where they send people back to.
 *
 * The providers are packages of their own ({@see ExternalSignInProviderInterface}). Each has this console's address
 * registered, and sends nobody anywhere else, so the address is a setting of the project, SEMITEXA_OS_EXTERNAL_SIGN_IN_URL
 * with `{provider}` in it, and never what a request says. It names one host, and only the site there offers them.
 *
 * Mutable: it reads the request's host (execution-scoped).
 */
#[AsService]
#[ExecutionScoped]
class OsExternalSignIn
{
    public const string URL = 'SEMITEXA_OS_EXTERNAL_SIGN_IN_URL';

    /** The page that asks whose account it is; the start of each provider's sign-in is under it. */
    public const string PATH = '/os/sign-in';

    private const string CALLBACK = self::PATH . '/{provider}/callback';

    #[Config(env: self::URL, default: '')]
    protected string $url = '';

    #[InjectAsMutable]
    protected Request $request;

    #[InjectAsReadonly]
    protected ExternalSignIn $external;

    #[InjectAsReadonly]
    protected OsAuthPolicy $policy;

    /** @return array<string, string> the providers offered here by id, as people know them */
    public function offered(): array
    {
        $offered = [];
        if ($this->policy->isRequired() && self::problem($this->url) === null
            && strtolower((string) parse_url($this->url, PHP_URL_HOST)) === strtolower($this->request->getHost())) {
            foreach ($this->external->offered() as $provider) {
                $offered[$provider->id()] = $provider->name();
            }
        }

        return $offered;
    }

    /**
     * For a page: what each button says and opens.
     *
     * @param string $next where the person was heading; '' for the shell
     * @return list<array{says: string, path: string}>
     */
    public function buttons(OsWords $words, string $next = ''): array
    {
        $buttons = [];
        foreach ($this->offered() as $id => $name) {
            $buttons[] = ['says' => $words->say('os.login.external.with', ['provider' => $name]), 'path' => self::PATH . '/' . $id . ($next === '' ? '' : '?' . http_build_query(['next' => $next]))];
        }

        return $buttons;
    }

    /** What the provider has registered; null for one that is not offered here. */
    public function callback(string $provider): ?string
    {
        return isset($this->offered()[$provider]) ? str_replace('{provider}', $provider, $this->url) : null;
    }

    /** What is wrong with the setting, in English, as the doctor says all else; null when nothing is. */
    public static function problem(string $url): ?string
    {
        if ($url === '') {
            return self::URL . ' is unset';
        }
        try {
            RedirectTarget::external(str_replace('{provider}', 'provider', $url));
        } catch (\InvalidArgumentException) {
            return self::URL . ' is not an https address';
        }
        $parts = parse_url($url);

        // Exactly: it is compared with what the provider has, and the router matches a literal path. The provider stands in the
        // path alone: a host with it would be no host of this site.
        return is_array($parts) && ($parts['path'] ?? '') === self::CALLBACK && substr_count($url, '{provider}') === 1 && !isset($parts['query']) && !isset($parts['fragment'])
            ? null
            : self::URL . ' does not open ' . self::CALLBACK;
    }
}
