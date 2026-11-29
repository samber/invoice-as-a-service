<?php

namespace App\Helpers;

/**
 * Parses the TRUSTED_PROXIES setting: a comma-separated list of proxy IPs or CIDR ranges
 * (for instance "10.0.0.0/8,192.168.1.1"), or "*".
 *
 * Requests coming from a trusted proxy have their client IP read from X-Forwarded-For, which is
 * also what the `throttle` middleware keys its buckets on. Behind a load balancer, trusting no
 * proxy puts every client in the load balancer's bucket.
 *
 * "*" trusts every hop of X-Forwarded-For, so a client can pick its own IP and dodge the
 * rate limit unless the load balancer strips the header the client sent. Prefer listing the
 * load balancer's addresses.
 *
 * A malformed entry is dropped: it trusts nothing, and the valid entries still apply. An unset
 * or empty value trusts no proxy.
 */
class TrustedProxies
{
    // Literal that trusts every proxy.
    public const ALL = '*';

    // Longest CIDR prefix of each address family.
    private const MAX_PREFIX_IPV4 = 32;
    private const MAX_PREFIX_IPV6 = 128;

    /**
     * @param mixed $raw the raw environment value; anything but a string counts as unset
     * @return array<int, string>|string the valid entries, or ALL
     */
    public static function parse(mixed $raw): array|string
    {
        if (!is_string($raw)) {
            return [];
        }

        $proxies = [];
        foreach (explode(',', $raw) as $item) {
            $item = trim($item);

            if ($item === self::ALL) {
                return self::ALL;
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
