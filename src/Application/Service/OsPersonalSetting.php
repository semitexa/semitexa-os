<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Service;

use Semitexa\Auth\Context\AuthContextStore;
use Semitexa\Platform\Settings\Domain\Contract\PersonalSettingClaimsInterface;
use Semitexa\Platform\Settings\Domain\Contract\SettingsStoreInterface;
use Semitexa\Platform\User\Auth\UserPrincipal;

/**
 * Where a console setting that belongs to one person is kept
 * (tk-os-console-private-per-user): open windows, how they are called,
 * theme, language, time zone, skin, keyboard layouts.
 *
 * A person signed in with an account keeps their own value. The site's value,
 * what everyone shared before these were per person, stays the default of
 * the site's owner and admins only; anyone else starts from nothing and does
 * not see it. With no account on the request (a desktop whose sign-in is off,
 * a machine), the site's value is read and written as before.
 *
 * The account is read on every call: the auth context is per coroutine.
 */
final class OsPersonalSetting
{
    /** What mark() is of, for the desktop and whoever is asked whose it is. */
    public const string DESKTOP = 'os/shell';

    /**
     * @param bool $sharedDefault whether the owner and admins fall back to the site's value; not for what is one person's
     *   only, as a name is
     */
    public static function read(SettingsStoreInterface $settings, string $module, string $key, bool $sharedDefault = true): mixed
    {
        $principal = AuthContextStore::getUser();
        $account = self::accountOf($principal);
        if ($account === null) {
            return $settings->get($module, $key);
        }
        // A value the person cleared ('') is theirs too: it does not fall back.
        $own = $settings->getForUser($module, $key, $account);
        if ($own !== null) {
            return $own;
        }
        if (!$sharedDefault || !self::managesTheSite()) {
            return null;
        }

        return $settings->get($module, $key);
    }

    public static function write(SettingsStoreInterface $settings, string $module, string $key, mixed $value): void
    {
        $account = self::accountOf(AuthContextStore::getUser());
        if ($account === null) {
            $settings->set($module, $key, $value);

            return;
        }
        $settings->setForUser($module, $key, $value, $account);
    }

    /**
     * Writes $next where {@see write()} would, if what is there still is $expected (as read without
     * the shared default). False: someone wrote meanwhile and nothing was written; read again.
     */
    public static function claim(SettingsStoreInterface $settings, PersonalSettingClaimsInterface $claims, string $module, string $key, mixed $expected, mixed $next): bool
    {
        $account = self::accountOf(AuthContextStore::getUser());

        return $account === null
            ? $settings->claim($module, $key, $expected, $next)
            : $claims->claimForUser($module, $key, $expected, $next, $account);
    }

    /**
     * Whoever the console served before settings were per person: the site's
     * owner or an admin, or a request with no account (the desktop). What the
     * site shared then is theirs; an editor's or a member's request is not.
     */
    public static function managesTheSite(): bool
    {
        $principal = AuthContextStore::getUser();

        return !$principal instanceof UserPrincipal || $principal->user->getRole()->canManageUsers();
    }

    /**
     * Whether what the console kept for everybody, a memory or a conversation, may become this account's for good: the
     * site's owner's, or an admin's of it. Not on somebody's own machine, where it is the person's at it, who has no
     * account. Nor, on one of several sites, the server's owner's, who may open each of them: nothing would give it back
     * to the people of that site.
     *
     * @param string|null $site the site of the request, null where the installation has one only
     */
    public static function mayTakeForGood(?string $site): bool
    {
        $principal = AuthContextStore::getUser();

        return $principal instanceof UserPrincipal && $principal->user->getRole()->canManageUsers() && !OsAuthPolicy::isOnesOwnMachine()
            && ($site === null || $principal->user->getTenantId() === $site);
    }

    /** The id of the account signed in on this request; null for nobody and for a principal that is no account. */
    public static function account(): ?string
    {
        return self::accountOf(AuthContextStore::getUser());
    }

    /**
     * The account of this request as a mark that does not say who it is. A page keeps the one it was made
     * with, for what it does later with the cookies of whoever is signed in by then. $of names what it is for.
     */
    public static function mark(string $of): string
    {
        return substr(hash('sha256', $of . '/' . (self::account() ?? '')), 0, 32);
    }

    private static function accountOf(mixed $principal): ?string
    {
        if (!$principal instanceof UserPrincipal) {
            return null;
        }
        $id = $principal->user->getId();

        return $id === '' ? null : $id;
    }
}
