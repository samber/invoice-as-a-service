<?php

namespace Tests\Feature;

use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * TRUSTED_PROXIES makes the app resolve the client IP from X-Forwarded-For, which is also the
 * key of the `throttle` middleware of the api group.
 */
class TrustedProxiesTest extends TestCase
{
    private const PROBE = '/api/ip-probe';

    // Name of the throttle bucket of a client: the api group applies `throttle:120,1`.
    private const ANONYMOUS_RATE_LIMIT_SEED = '|';

    protected function tearDown(): void
    {
        $this->setTrustedProxies(null);
        TrustProxies::flushState();
        parent::tearDown();
    }

    /**
     * The middleware is configured once, when the HTTP kernel is first resolved, so a test that
     * changes the variable has to boot a fresh application.
     */
    private function setTrustedProxies(?string $value): void
    {
        if ($value === null) {
            putenv('TRUSTED_PROXIES');
            unset($_ENV['TRUSTED_PROXIES'], $_SERVER['TRUSTED_PROXIES']);

            return;
        }

        putenv('TRUSTED_PROXIES=' . $value);
        $_ENV['TRUSTED_PROXIES'] = $value;
        $_SERVER['TRUSTED_PROXIES'] = $value;
    }

    private function bootWith(?string $value): void
    {
        TrustProxies::flushState();
        $this->setTrustedProxies($value);
        $this->refreshApplication();
        // The rate limiter counts in the default cache store, a shared file store otherwise
        // (config/cache.php reads CACHE_DRIVER, not the CACHE_STORE of phpunit.xml).
        config(['cache.default' => 'array']);
        Route::middleware('api')->get(self::PROBE, fn (Request $request) => $request->ip());
    }

    private function probe(string $remoteAddr, ?string $forwardedFor = null): string
    {
        $headers = $forwardedFor === null ? [] : ['X-Forwarded-For' => $forwardedFor];

        return $this->withServerVariables(['REMOTE_ADDR' => $remoteAddr])
            ->get(self::PROBE, $headers)
            ->assertOk()
            ->getContent();
    }

    public function testUnsetTrustsTheDirectPeer(): void
    {
        $this->bootWith(null);

        $this->assertSame('203.0.113.9', $this->probe('10.1.2.3', '203.0.113.9'));
    }

    public function testEmptyTrustsTheDirectPeer(): void
    {
        $this->bootWith('');

        $this->assertSame('203.0.113.9', $this->probe('10.1.2.3', '203.0.113.9'));
    }

    public function testDefaultIgnoresEntriesWrittenByTheClient(): void
    {
        $this->bootWith(null);

        // The client sent "1.2.3.4"; the proxy appended the address it received the request from.
        $this->assertSame('203.0.113.9', $this->probe('10.1.2.3', '1.2.3.4, 203.0.113.9'));
        $this->assertSame('203.0.113.9', $this->probe('10.1.2.3', '1.2.3.4, 5.6.7.8, 203.0.113.9'));
    }

    public function testDefaultUsesThePeerWithoutForwardedHeader(): void
    {
        $this->bootWith(null);

        $this->assertSame('10.1.2.3', $this->probe('10.1.2.3'));
    }

    #[DataProvider('noneProvider')]
    public function testNoneTrustsNoProxy(string $value): void
    {
        $this->bootWith($value);

        $this->assertSame('10.1.2.3', $this->probe('10.1.2.3', '203.0.113.9'));
    }

    public static function noneProvider(): array
    {
        return [['none'], ['NONE'], [' None ']];
    }

    public function testDoubleWildcardOfLaravelBehavesLikeSingleWildcard(): void
    {
        $this->bootWith('*');
        TrustProxies::at('**');

        $this->assertSame('1.2.3.4', $this->probe('198.51.100.7', '1.2.3.4, 203.0.113.9'));
    }

    public function testWithoutForwardedHeaderTheRemoteAddressIsUsed(): void
    {
        $this->bootWith('10.0.0.0/8');

        $this->assertSame('10.1.2.3', $this->probe('10.1.2.3'));
    }

    public function testCidrTrustsRequestsFromInsideTheRange(): void
    {
        $this->bootWith('10.0.0.0/8');

        $this->assertSame('203.0.113.9', $this->probe('10.1.2.3', '203.0.113.9'));
    }

    public function testCidrIgnoresForwardedHeaderFromOutsideTheRange(): void
    {
        $this->bootWith('10.0.0.0/8');

        $this->assertSame('198.51.100.7', $this->probe('198.51.100.7', '203.0.113.9'));
    }

    public function testExactIp(): void
    {
        $this->bootWith('192.168.1.1');

        $this->assertSame('203.0.113.9', $this->probe('192.168.1.1', '203.0.113.9'));
        $this->assertSame('192.168.1.2', $this->probe('192.168.1.2', '203.0.113.9'));
    }

    public function testListWithSpacesAndEmptyItems(): void
    {
        $this->bootWith(' 10.0.0.1 , ,172.16.0.0/12');

        $this->assertSame('203.0.113.9', $this->probe('10.0.0.1', '203.0.113.9'));
        $this->assertSame('203.0.113.9', $this->probe('172.16.5.5', '203.0.113.9'));
        $this->assertSame('10.0.0.2', $this->probe('10.0.0.2', '203.0.113.9'));
    }

    public function testIpv6Range(): void
    {
        $this->bootWith('2001:db8::/32');

        $this->assertSame('203.0.113.9', $this->probe('2001:db8::1', '203.0.113.9'));
        $this->assertSame('2001:db9::1', $this->probe('2001:db9::1', '203.0.113.9'));
    }

    public function testWildcardTrustsEveryProxy(): void
    {
        $this->bootWith('*');

        $this->assertSame('203.0.113.9', $this->probe('198.51.100.7', '203.0.113.9'));
    }

    public function testSeveralHopsResolveToTheFirstUntrustedAddress(): void
    {
        $this->bootWith('10.0.0.0/8');

        // client -> edge 10.0.0.5 -> load balancer 10.0.0.1 -> app. A client-supplied first hop
        // ("1.2.3.4") sits left of the real client and is not trusted.
        $this->assertSame('203.0.113.9', $this->probe('10.0.0.1', '1.2.3.4, 203.0.113.9, 10.0.0.5'));
    }

    public function testWildcardTrustsEveryHopSoAClientCanChooseItsIp(): void
    {
        $this->bootWith('*');

        // Documents the trade-off of `*`: the load balancer must strip client-supplied headers.
        $this->assertSame('1.2.3.4', $this->probe('198.51.100.7', '1.2.3.4, 203.0.113.9'));
    }

    #[DataProvider('malformedProvider')]
    public function testMalformedValueDoesNotBreakBootAndTrustsNothing(string $value): void
    {
        $this->bootWith($value);

        $this->assertSame('10.1.2.3', $this->probe('10.1.2.3', '203.0.113.9'));
    }

    public static function malformedProvider(): array
    {
        return [
            'hostname' => ['proxy.example.com'],
            'prefix out of range' => ['10.0.0.0/33'],
            'garbage' => ['!!!,,/'],
        ];
    }

    public function testMalformedEntryDoesNotDisableTheValidOnes(): void
    {
        $this->bootWith('bogus,10.0.0.0/8');

        $this->assertSame('203.0.113.9', $this->probe('10.1.2.3', '203.0.113.9'));
    }

    public function testClientsBehindATrustedProxyHaveSeparateRateLimitBuckets(): void
    {
        $this->bootWith('10.0.0.0/8');

        $this->probe('10.0.0.1', '203.0.113.9');
        $this->probe('10.0.0.1', '203.0.113.9');
        $this->probe('10.0.0.1', '198.51.100.7');

        $this->assertSame(2, $this->attempts('203.0.113.9'));
        $this->assertSame(1, $this->attempts('198.51.100.7'));
        $this->assertSame(0, $this->attempts('10.0.0.1'));
    }

    public function testClientsBehindTheDefaultProxyHaveSeparateRateLimitBuckets(): void
    {
        $this->bootWith(null);

        $this->probe('10.0.0.1', '203.0.113.9');
        $this->probe('10.0.0.1', '198.51.100.7');

        $this->assertSame(1, $this->attempts('203.0.113.9'));
        $this->assertSame(1, $this->attempts('198.51.100.7'));
        $this->assertSame(0, $this->attempts('10.0.0.1'));
    }

    public function testClientsBehindAnUntrustedProxyShareOneRateLimitBucket(): void
    {
        $this->bootWith('none');

        $this->probe('10.0.0.1', '203.0.113.9');
        $this->probe('10.0.0.1', '198.51.100.7');

        $this->assertSame(2, $this->attempts('10.0.0.1'));
        $this->assertSame(0, $this->attempts('203.0.113.9'));
    }

    // Requests made so far under the throttle bucket of an anonymous client with this IP.
    private function attempts(string $ip): int
    {
        return RateLimiter::attempts(sha1(self::ANONYMOUS_RATE_LIMIT_SEED . $ip));
    }
}
