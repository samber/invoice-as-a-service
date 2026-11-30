<?php

namespace App\Rules;

use Illuminate\Contracts\Validation\Rule;

// Guards against SSRF: dompdf fetches company.logo_url server-side (isRemoteEnabled),
// so the URL must be a public http(s) resource, never an internal/reserved address or
// a non-http scheme (file://, php://, gopher://...).
class PublicHttpUrl implements Rule
{
    /** @var (callable(string): array<int, string>)|null Replaces the DNS lookup; tests only. */
    private static $resolver = null;

    /**
     * Replaces the DNS lookup with $resolver (host => list of IP strings), or restores the real
     * one with null. Keeps validation tests offline and deterministic.
     */
    public static function resolveUsing(?callable $resolver): void
    {
        self::$resolver = $resolver;
    }

    /** @return array<int, string> every A and AAAA address of $host */
    private static function resolve(string $host): array
    {
        if (self::$resolver !== null)
            return (self::$resolver)($host);

        $ips = [];
        $records = @dns_get_record($host, DNS_A | DNS_AAAA);
        foreach ($records ?: [] as $r) {
            if (isset($r['ip']))   $ips[] = $r['ip'];
            if (isset($r['ipv6'])) $ips[] = $r['ipv6'];
        }

        return $ips;
    }

    public function passes($attribute, $value)
    {
        if (!is_string($value) || $value === '')
            return false;

        $parts = parse_url($value);
        if ($parts === false || !isset($parts['scheme'], $parts['host']))
            return false;

        if (!in_array(strtolower($parts['scheme']), ['http', 'https'], true))
            return false;

        $host = $parts['host'];

        // Resolve every A/AAAA record and reject any address in a private or reserved range.
        $ips = self::resolve($host);
        if (filter_var($host, FILTER_VALIDATE_IP))
            $ips[] = $host;

        if (count($ips) === 0)
            return false;

        foreach ($ips as $ip) {
            if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE))
                return false;
        }

        return true;
    }

    public function message()
    {
        return 'The :attribute must be a public http(s) URL.';
    }
}
