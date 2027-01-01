<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Service;

use Semitexa\Core\Attribute\AsService;
use Semitexa\Core\Attribute\ExecutionScoped;
use Semitexa\Core\Attribute\InjectAsMutable;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Log\FallbackErrorLogger;
use Semitexa\Platform\User\Application\Service\ExternalAccounts;
use Semitexa\Platform\User\Domain\Model\ExternalSignInMethod;
use Semitexa\Platform\User\Domain\Model\PlatformUser;

/**
 * "Ways to sign in" in an account's Settings: the providers' accounts that sign in to it, each to take away, and the
 * providers it can add. Nothing where there is neither.
 *
 * Mutable: it asks what is offered on the request's host (execution-scoped).
 */
#[AsService]
#[ExecutionScoped]
class SettingsSignInWays
{
    private const string TEXTS = 'os.settings.ways.';

    #[InjectAsMutable]
    protected OsExternalSignIn $external;

    #[InjectAsReadonly]
    protected ExternalAccounts $accounts;

    /** @param string $said what came of adding one just now: the rest of a key under `os.login.external.said.`, '' for nothing */
    public function html(PlatformUser $user, OsWords $words, string $said = ''): string
    {
        $offered = $this->external->offered();
        try {
            $ways = $this->accounts->of($user);
            $removable = $ways !== [] && $this->accounts->mayDisconnect($user);
        } catch (\Throwable $e) {
            FallbackErrorLogger::log('Settings could not list how the account signs in', ['error' => $e->getMessage()]);

            return $offered === [] ? '' : self::heading($words) . '<div class="hint err">' . $words->html(self::TEXTS . 'unread') . '</div>';
        }
        if ($ways === [] && $offered === []) {
            return '';
        }
        $rows = array_map(static fn (ExternalSignInMethod $way): string => self::row($way, $offered[$way->provider] ?? $way->provider, $removable, $words), $ways);
        $more = '';
        foreach (array_diff_key($offered, array_column($ways, 'id', 'provider')) as $id => $name) {
            // Out of the window: no provider lets its page be framed.
            $more .= '<a class="button quiet" target="_top" href="' . OsExternalSignIn::PATH . '/' . OsWords::escaped($id) . '?connect=1">' . $words->html(self::TEXTS . 'connect', ['provider' => $name]) . '</a>';
        }

        return self::heading($words)
            . '<div class="note tight">' . $words->html(self::TEXTS . 'note') . '</div>'
            . ($said === '' ? '' : '<div class="hint ' . ($said === 'connected' ? 'ok' : 'err') . '" id="ways-said" role="status">' . $words->html('os.login.external.said.' . $said) . '</div>')
            . ($rows === [] ? '' : '<ul class="rows" id="ways">' . implode('', $rows) . '</ul>')
            . ($more === '' ? '' : '<div class="actions">' . $more . '</div>');
    }

    private static function heading(OsWords $words): string
    {
        return '<h3>' . $words->html(self::TEXTS . 'title') . '</h3>';
    }

    private static function row(ExternalSignInMethod $way, string $provider, bool $removable, OsWords $words): string
    {
        $who = $provider . ': ' . ($way->name === '' ? $way->address : $way->name . ' (' . $way->address . ')');
        $when = $words->say(self::TEXTS . 'since', ['at' => $words->when($way->connectedAt)])
            . ($way->lastUsedAt === null ? '' : ' · ' . $words->say(self::TEXTS . 'used', ['at' => $words->when($way->lastUsedAt)]));

        return '<li><span class="what">' . OsWords::escaped($who) . '<span class="when">' . OsWords::escaped($when) . '</span></span>'
            . ($removable
                ? '<button class="quiet end-way" type="button" data-way="' . OsWords::escaped($way->id) . '">' . $words->html(self::TEXTS . 'end') . '</button>'
                : '<span class="tag off">' . $words->html(self::TEXTS . 'only') . '</span>')
            . '</li>';
    }
}
