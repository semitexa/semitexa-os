<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Service;

/**
 * The address of a model provider. The server's owner may name any host, their own machines included; what a site's
 * own admin may name is not decided here, and nothing of theirs is taken yet.
 */
final class ModelAddress
{
    public const int MAX = 255;

    /** Names that no public host has. Where a network's own DNS sends one of them is up to whoever runs that network. */
    private const array NEAR = ['localhost', 'local', 'internal', 'lan', 'test'];

    /** As it is kept, without a slash at its end; null = this is no address of a provider. */
    public static function normalised(string $address): ?string
    {
        $address = rtrim(trim($address), '/');
        // A host in Latin letters, a port, a path. Nothing before an @, no query, no fragment: a secret would hide
        // there, and a reader would take another part for the host.
        if (strlen($address) > self::MAX || preg_match('~^https?://(\[[0-9a-f:]+\]|[a-z0-9]([a-z0-9.-]*[a-z0-9])?)(:(\d{1,5}))?(/[\w.\~!$&\'()*+,;=:%-]+)*$~iD', $address, $part) !== 1) {
            return null;
        }
        $host = strtolower($part[1]);
        $port = (int) ($part[4] ?? 0);
        $last = substr($host, (int) strrpos('.' . $host, '.'));
        $known = match (true) {
            $host[0] === '[' => filter_var(trim($host, '[]'), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false,
            // 134744072 and 0x8.0x8 are addresses too, and look like names.
            preg_match('/^(\d+|0x[0-9a-f]*)$/D', $last) === 1 => filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false,
            default => !str_contains($host, '..'),
        };

        return $known && $port <= 65535 ? $address : null;
    }

    /** Whether a key may be sent there: over https anywhere, over http only to what is, by its name or number, a machine of one's own. */
    public static function takesAKey(string $address): bool
    {
        if (stripos($address, 'https://') === 0) {
            return true;
        }
        $host = strtolower((string) parse_url($address, PHP_URL_HOST));
        $ip = trim($host, '[]');
        if (filter_var($ip, FILTER_VALIDATE_IP) !== false) {
            return self::isNear((string) inet_pton($ip));
        }

        return $host !== '' && (!str_contains($host, '.') || in_array(substr($host, (int) strrpos($host, '.') + 1), self::NEAR, true));
    }

    /** Loopback and the private networks: 127/8, 10/8, 172.16/12, 192.168/16, ::1, fc00::/7. */
    private static function isNear(string $ip): bool
    {
        [$first, $second] = [ord($ip[0]), ord($ip[1])];

        return strlen($ip) === 4
            ? $first === 127 || $first === 10 || ($first === 172 && ($second & 0xF0) === 16) || ($first === 192 && $second === 168)
            : $ip === str_repeat("\0", 15) . "\1" || ($first & 0xFE) === 0xFC;
    }
}
