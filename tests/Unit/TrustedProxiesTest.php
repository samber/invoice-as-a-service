<?php

namespace Tests\Unit;

use App\Helpers\TrustedProxies;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Parsing of the TRUSTED_PROXIES environment variable.
 */
class TrustedProxiesTest extends TestCase
{
    #[DataProvider('parseProvider')]
    public function testParse(mixed $raw, array|string $expected): void
    {
        $this->assertSame($expected, TrustedProxies::parse($raw));
    }

    public static function parseProvider(): array
    {
        return [
            // Unset or blank: the default trusts the direct peer only.
            'unset' => [null, ['REMOTE_ADDR']],
            'empty string' => ['', ['REMOTE_ADDR']],
            'blank string' => ['   ', ['REMOTE_ADDR']],
            // A value that was written but holds nothing valid trusts nothing, never the default.
            'only separators' => [' , ,, ', []],
            'non-string env value' => [true, []],
            'none' => ['none', []],
            'none uppercase' => ['NONE', []],
            'none with spaces' => [' None ', []],
            'none next to a valid entry' => ['10.0.0.1,none', []],
            'single ip' => ['10.0.0.1', ['10.0.0.1']],
            'single cidr' => ['10.0.0.0/8', ['10.0.0.0/8']],
            'whitespace and empty items' => [' 10.0.0.1 , ,10.0.0.0/8', ['10.0.0.1', '10.0.0.0/8']],
            'ipv6 address' => ['::1', ['::1']],
            'ipv6 cidr' => ['2001:db8::/32', ['2001:db8::/32']],
            'wildcard' => ['*', '*'],
            'wildcard with spaces' => [' * ', '*'],
            'wildcard wins over the list' => ['10.0.0.1,*', '*'],
            // Pivot values of the CIDR prefix.
            'ipv4 prefix 0' => ['0.0.0.0/0', ['0.0.0.0/0']],
            'ipv4 prefix 32' => ['10.0.0.1/32', ['10.0.0.1/32']],
            'ipv4 prefix 33' => ['10.0.0.0/33', []],
            'ipv4 prefix -1' => ['10.0.0.0/-1', []],
            'ipv6 prefix 128' => ['::1/128', ['::1/128']],
            'ipv6 prefix 129' => ['::1/129', []],
            // Malformed entries are dropped one by one: they trust nothing, the others still apply.
            'not an ip' => ['proxy.example.com', []],
            'out of range octet' => ['300.1.1.1', []],
            'empty prefix' => ['10.0.0.0/', []],
            'non numeric prefix' => ['10.0.0.0/abc', []],
            'double slash' => ['10.0.0.0/8/8', []],
            'malformed entry next to valid ones' => ['bogus,10.0.0.1,10.0.0.0/99', ['10.0.0.1']],
            'two wildcards' => ['**', []],
        ];
    }
}
