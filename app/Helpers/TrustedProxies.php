<?php

namespace App\Helpers;

/**
 * Parses the TRUSTED_PROXIES setting, which says which peers may tell the app the client IP
 * through X-Forwarded-For (and -Host, -Port, -Proto). The client IP is also the key of the
 * `throttle` middleware.
 *
 * - unset or empty (default): trust the direct peer only. The app is almost always deployed
 *   behind one reverse proxy, which appends the address it received the request from. The
 *   client IP is that rightmost entry, so entries a client wrote on the left are ignored.
 *   When the app is reachable directly, with no proxy in front, a client can forge the header
 *   and pick its own IP: use a list or "none" there.
 * - "none" (any case): trust nothing, the client IP is the TCP peer.
 * - a comma-separated list of IPs and CIDR ranges, for instance "10.0.0.0/8,192.168.1.1":
 *   trust only peers in the list. A malformed entry is dropped. When every entry is malformed,
 *   nothing is trusted: it never falls back to the default.
 * - "*": trust every hop of X-Forwarded-For, so the leftmost entry, which the client writes,
 *   wins. Only for a first proxy that replaces the header the client sent.
 */
class TrustedProxies
{
    // Literal that trusts every proxy and every hop.
    public const ALL = '*';

    // Literal that trusts nothing.
    public const NONE = 'none';

    // Laravel replaces this entry with the address of the direct peer of each request.
    public const PEER = 'REMOTE_ADDR';

    // Longest CIDR prefix of each address family.
    private const MAX_PREFIX_IPV4 = 32;
    private const MAX_PREFIX_IPV6 = 128;

    /**
     * @param mixed $raw the raw environment value; null and '' mean unset, any other
     *                   non-string value is malformed
     * @return array<int, string>|string the entries to trust, or ALL
     */
    public static function parse(mixed $raw): array|string
    {
        if ($raw === null) {
            return [self::PEER];
        }

        if (!is_string($raw)) {
            return [];
        }

        if (trim($raw) === '') {
            return [self::PEER];
        }

        $proxies = [];
        foreach (explode(',', $raw) as $item) {
            $item = trim($item);

            if ($item === self::ALL) {
                return self::ALL;
            }

            if (strcasecmp($item, self::NONE) === 0) {
                return [];
            }

            if ($item !== '' && self::isValid($item)) {
                $proxies[] = $item;
            }
        }

        return $proxies;
    }

    private static function isValid(string $entry): bool
    {
        $parts = explode('/', $entry);
        if (count($parts) > 2) {
            return false;
        }

        $address = $parts[0];
        if (filter_var($address, FILTER_VALIDATE_IP) === false) {
            return false;
        }

        if (count($parts) === 1) {
            return true;
        }

        $prefix = $parts[1];
        if (!ctype_digit($prefix)) {
            return false;
        }

        $max = filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false
            ? self::MAX_PREFIX_IPV6
            : self::MAX_PREFIX_IPV4;

        return (int) $prefix <= $max;
    }
}
