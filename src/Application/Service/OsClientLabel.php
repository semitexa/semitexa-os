<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Service;

/**
 * The coarse name a sign-in is listed under, from its User-Agent: "Firefox on Linux". Only the
 * browser family and the system, never a version or anything finer, so the sessions list helps a
 * person recognise their own devices without the table keeping a fingerprint (account-security).
 */
final class OsClientLabel
{
    public static function of(?string $userAgent): string
    {
        $ua = (string) $userAgent;
        if (trim($ua) === '') {
            return '';
        }

        // Order matters: Edge and Opera say Chrome, Chrome says Safari, iOS says Mac OS X.
        $browser = match (true) {
            str_contains($ua, 'Edg/') || str_contains($ua, 'EdgA/') || str_contains($ua, 'EdgiOS/') => 'Edge',
            str_contains($ua, 'OPR/') || str_contains($ua, 'Opera') => 'Opera',
            str_contains($ua, 'Firefox/') || str_contains($ua, 'FxiOS/') => 'Firefox',
            str_contains($ua, 'Chrome/') || str_contains($ua, 'CriOS/') || str_contains($ua, 'Chromium/') => 'Chrome',
            str_contains($ua, 'Safari/') => 'Safari',
            default => 'A browser',
        };
        $system = match (true) {
            str_contains($ua, 'iPhone') || str_contains($ua, 'iPad') || str_contains($ua, 'iPod') => 'iOS',
            str_contains($ua, 'Android') => 'Android',
            str_contains($ua, 'Windows') => 'Windows',
            str_contains($ua, 'CrOS') => 'ChromeOS',
            str_contains($ua, 'Mac OS X') || str_contains($ua, 'Macintosh') => 'macOS',
            str_contains($ua, 'Linux') => 'Linux',
            default => '',
        };

        return $system === '' ? $browser : $browser . ' on ' . $system;
    }
}
