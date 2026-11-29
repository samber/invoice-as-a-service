<?php

namespace App\Helpers;

use GuzzleHttp\Psr7\Uri;

/**
 * Decides whether an outgoing request may contact a host: the host must be, or resolve only to,
 * public unicast addresses. Use it for destinations that come from the API caller, never for ones
 * the operator configured (a self-hosted service on a private address is legitimate there).
 *
 * Checking a name and then letting the HTTP client resolve it again leaves a window where the DNS
 * answer can change. curlOptionsFor() closes it: it resolves once, checks every address and returns
 * the cURL options that make the client connect to exactly those addresses.
 *
 * Resolved from the container. Tests bind an instance with a fake resolver and, when they need to
 * reach a local stand-in server, a trusted address. Nothing in the request or the configuration
 * can add trusted addresses: the production instance is built with none.
 */
class PublicHost
{
    // Every IPv4 range that is not a public unicast destination (IANA special-purpose registry).
    // filter_var's FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE covers most of them, but
    // not 100.64.0.0/10, 192.0.0.0/24, 198.18.0.0/15 or the documentation ranges on every PHP version.
    private const BLOCKED_IPV4 = [
        '0.0.0.0/8',        // "this network", unspecified
        '10.0.0.0/8',       // private
        '100.64.0.0/10',    // carrier-grade NAT
        '127.0.0.0/8',      // loopback
        '169.254.0.0/16',   // link-local, cloud metadata services
        '172.16.0.0/12',    // private
        '192.0.0.0/24',     // IETF protocol assignments
        '192.0.2.0/24',     // documentation (TEST-NET-1)
        '192.88.99.0/24',   // 6to4 relay anycast
        '192.168.0.0/16',   // private
        '198.18.0.0/15',    // benchmarking
        '198.51.100.0/24',  // documentation (TEST-NET-2)
        '203.0.113.0/24',   // documentation (TEST-NET-3)
        '224.0.0.0/4',      // multicast
        '240.0.0.0/4',      // reserved, broadcast
    ];

    // Only 2000::/3 holds global unicast IPv6 addresses. Everything outside it (loopback, ULA,
    // link-local, multicast...) is refused; these are the non-public blocks inside it.
    private const GLOBAL_UNICAST_IPV6 = '2000::/3';
    private const BLOCKED_IPV6 = [
        '2001::/23',        // IETF protocol assignments, Teredo (embeds an obfuscated IPv4 address)
        '2001:db8::/32',    // documentation
        '3fff::/20',        // documentation
    ];

    // IPv6 forms that carry an IPv4 address: [prefix, offset of the IPv4 bytes].
    private const EMBEDDED_IPV4 = [
        ['::ffff:0:0/96', 12],  // IPv4-mapped
        ['64:ff9b::/96', 12],   // NAT64
        ['2002::/16', 2],       // 6to4
    ];

    // Schemes the HTTP client may use, with the port it connects to when the URL names none.
    private const DEFAULT_PORTS = ['http' => 80, 'https' => 443];

    private HostResolver $resolver;

    /** @var string[] packed addresses accepted even though they are not public */
    private array $trusted;

    /**
     * @param  string[]  $trustedAddresses  addresses to accept although they are not public. For tests only.
     */
    public function __construct(?HostResolver $resolver = null, array $trustedAddresses = [])
    {
        $this->resolver = $resolver ?? new DnsHostResolver();
        $this->trusted = array_values(array_filter(array_map(fn ($ip) => @inet_pton($ip), $trustedAddresses)));
    }

    /**
     * Returns the cURL options that pin the URL's host to its checked addresses, or no option when
     * the host is an IP literal (cURL does not resolve it).
     *
     * @throws HostNotAllowed when the URL is malformed, is not http(s), or its host is refused
     */
    public function curlOptionsFor(string $url): array
    {
        try {
            // The same parser Guzzle uses, so the host checked here is the host the request goes to.
            $uri = new Uri($url);
        } catch (\InvalidArgumentException) {
            throw new HostNotAllowed('The URL is malformed.');
        }

        $scheme = strtolower($uri->getScheme());
        if (!isset(self::DEFAULT_PORTS[$scheme])) {
            throw new HostNotAllowed('The URL scheme is not allowed.');
        }

        [$host, $isLiteral] = self::normalizeHost($uri->getHost());
        $addresses = $this->checkNormalized($host, $isLiteral);
        if ($isLiteral) {
            return [];
        }

        $port = $uri->getPort() ?? self::DEFAULT_PORTS[$scheme];
        $list = implode(',', array_map(fn ($ip) => str_contains($ip, ':') ? "[{$ip}]" : $ip, $addresses));

        // The trailing-dot spelling is pinned too, whichever form cURL ends up matching.
        return [CURLOPT_RESOLVE => ["{$host}:{$port}:{$list}", "{$host}.:{$port}:{$list}"]];
    }

    /**
     * Returns the addresses of $host, IPv4 first, when all of them may be contacted.
     *
     * @param  string  $host  host name or IP literal, IPv6 literals in brackets or not
     * @return string[]
     *
     * @throws HostNotAllowed
     */
    public function check(string $host): array
    {
        [$host, $isLiteral] = self::normalizeHost($host);

        return $this->checkNormalized($host, $isLiteral);
    }

    /**
     * True for a public unicast IPv4 or IPv6 address. IPv6 forms that embed an IPv4 address are
     * judged on that IPv4 address.
     */
    public static function isPublicAddress(string $ip): bool
    {
        $bin = filter_var($ip, FILTER_VALIDATE_IP) !== false ? inet_pton($ip) : false;
        if ($bin === false) {
            return false;
        }

        if (strlen($bin) === 4) {
            return self::isPublicIpv4($bin);
        }

        foreach (self::EMBEDDED_IPV4 as [$prefix, $offset]) {
            if (self::inCidr($bin, $prefix)) {
                return self::isPublicIpv4(substr($bin, $offset, 4));
            }
        }

        if (!self::inCidr($bin, self::GLOBAL_UNICAST_IPV6)) {
            return false;
        }
        foreach (self::BLOCKED_IPV6 as $cidr) {
            if (self::inCidr($bin, $cidr)) {
                return false;
            }
        }

        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }

    /** @return array{0: string, 1: bool} lower-case host without brackets or trailing dot, and whether it is an IP literal */
    private static function normalizeHost(string $host): array
    {
        $host = strtolower($host);

        if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
            $inner = substr($host, 1, -1);
            if (filter_var($inner, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
                // Brackets only hold IPv6 literals; this also refuses zone ids (fe80::1%25en0).
                throw new HostNotAllowed('The host is not allowed.');
            }

            return [$inner, true];
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return [$host, true];
        }

        // A trailing dot is valid on a name ("bucket.example.") but not on an IP literal: resolvers
        // may then look "127.0.0.1." up as a name.
        if (str_ends_with($host, '.')) {
            $host = substr($host, 0, -1);
            if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
                throw new HostNotAllowed('The host is not allowed.');
            }
        }

        // Dot-separated labels of letters, digits, '-' and '_' (some DNS names use it).
        if (!preg_match('/^[a-z0-9_-]+(\.[a-z0-9_-]+)*$/', $host)) {
            throw new HostNotAllowed('The host is not allowed.');
        }

        // Only numbers: a non-canonical IPv4 spelling (2130706433, 0177.0.0.1, 0x7f.1, 127.1) that
        // inet_aton() and some HTTP clients read as an address. No real host name looks like this.
        if (preg_match('/^(0x[0-9a-f]*|[0-9]+)(\.(0x[0-9a-f]*|[0-9]+))*$/', $host)) {
            throw new HostNotAllowed('The host is not allowed.');
        }

        // RFC 6761: "localhost" and its subdomains are loopback, and cURL resolves them without DNS.
        if ($host === 'localhost' || str_ends_with($host, '.localhost')) {
            throw new HostNotAllowed('The host is not allowed.');
        }

        return [$host, false];
    }

    /** @return string[] */
    private function checkNormalized(string $host, bool $isLiteral): array
    {
        $addresses = $isLiteral ? [$host] : $this->resolver->resolve($host);
        if ($addresses === []) {
            throw new HostNotAllowed('The host does not resolve.');
        }

        $allowed = [];
        foreach ($addresses as $ip) {
            $bin = filter_var($ip, FILTER_VALIDATE_IP) !== false ? inet_pton($ip) : false;
            // One refused address refuses the host: the client could connect to any of them.
            if ($bin === false || (!self::isPublicAddress($ip) && !in_array($bin, $this->trusted, true))) {
                throw new HostNotAllowed('The host resolves to an address that is not allowed.');
            }
            $allowed[] = inet_ntop($bin);
        }

        usort($allowed, fn ($a, $b) => str_contains($a, ':') <=> str_contains($b, ':'));

        return array_values(array_unique($allowed));
    }

    private static function inCidr(string $bin, string $cidr): bool
    {
        [$network, $bits] = explode('/', $cidr);
        $net = inet_pton($network);
        if (strlen($net) !== strlen($bin)) {
            return false;
        }

        $bits = (int) $bits;
        $bytes = intdiv($bits, 8);
        if (substr($bin, 0, $bytes) !== substr($net, 0, $bytes)) {
            return false;
        }

        $rest = $bits % 8;
        if ($rest === 0) {
            return true;
        }
        $mask = (0xff << (8 - $rest)) & 0xff;

        return (ord($bin[$bytes]) & $mask) === (ord($net[$bytes]) & $mask);
    }

    private static function isPublicIpv4(string $bin): bool
    {
        foreach (self::BLOCKED_IPV4 as $cidr) {
            if (self::inCidr($bin, $cidr)) {
                return false;
            }
        }

        return filter_var(inet_ntop($bin), FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }
}
