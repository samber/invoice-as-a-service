<?php

namespace Tests\Unit;

use App\Helpers\HostNotAllowed;
use App\Helpers\PublicHost;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakeHostResolver;

/**
 * PublicHost refuses any host that is, or resolves to, a non-public address. DNS is faked:
 * no test here touches the network.
 */
class PublicHostTest extends TestCase
{
    private function guard(array $answers = [], array $trusted = []): PublicHost
    {
        return new PublicHost(new FakeHostResolver($answers), $trusted);
    }

    private function assertRefused(PublicHost $guard, string $host): void
    {
        try {
            $guard->check($host);
            $this->fail("{$host} was accepted");
        } catch (HostNotAllowed $e) {
            $this->addToAssertionCount(1);
        }
    }

    // --- address classes ------------------------------------------------------

    #[DataProvider('nonPublicAddressProvider')]
    public function testNonPublicAddressIsRefused(string $ip): void
    {
        $this->assertFalse(PublicHost::isPublicAddress($ip));
        // As an IP literal host and as a DNS answer.
        $this->assertRefused($this->guard(), str_contains($ip, ':') ? "[{$ip}]" : $ip);
        $this->assertRefused($this->guard(['bucket.example' => [$ip]]), 'bucket.example');
    }

    public static function nonPublicAddressProvider(): array
    {
        return [
            // IPv4
            'unspecified' => ['0.0.0.0'],
            'this network' => ['0.255.255.255'],
            'private 10/8 low' => ['10.0.0.0'],
            'private 10/8 high' => ['10.255.255.255'],
            'CGNAT low' => ['100.64.0.0'],
            'CGNAT high' => ['100.127.255.255'],
            'loopback' => ['127.0.0.1'],
            'loopback high' => ['127.255.255.254'],
            'link-local' => ['169.254.0.1'],
            'cloud metadata' => ['169.254.169.254'],
            'private 172.16/12 low' => ['172.16.0.0'],
            'private 172.16/12 high' => ['172.31.255.255'],
            'IETF protocol assignments' => ['192.0.0.8'],
            'documentation TEST-NET-1' => ['192.0.2.1'],
            '6to4 relay anycast' => ['192.88.99.1'],
            'private 192.168/16' => ['192.168.1.1'],
            'benchmark low' => ['198.18.0.1'],
            'benchmark high' => ['198.19.255.255'],
            'documentation TEST-NET-2' => ['198.51.100.1'],
            'documentation TEST-NET-3' => ['203.0.113.1'],
            'multicast' => ['224.0.0.1'],
            'multicast high' => ['239.255.255.255'],
            'reserved' => ['240.0.0.1'],
            'broadcast' => ['255.255.255.255'],
            // IPv6
            'v6 unspecified' => ['::'],
            'v6 loopback' => ['::1'],
            'v6 loopback long form' => ['0:0:0:0:0:0:0:1'],
            'v4-compatible loopback' => ['::127.0.0.1'],
            'v4-compatible public' => ['::8.8.8.8'],
            'v4-mapped loopback' => ['::ffff:127.0.0.1'],
            'v4-mapped loopback hex' => ['::ffff:7f00:1'],
            'v4-mapped private' => ['::ffff:10.0.0.1'],
            'v4-mapped metadata' => ['::ffff:169.254.169.254'],
            'v4-mapped CGNAT' => ['::ffff:100.64.0.1'],
            'v4-mapped long form' => ['0:0:0:0:0:ffff:c0a8:0101'],
            'NAT64 of private' => ['64:ff9b::a00:1'],
            'NAT64 local-use' => ['64:ff9b:1::1'],
            'discard-only' => ['100::1'],
            'Teredo' => ['2001::1'],
            'documentation' => ['2001:db8::1'],
            '6to4 of private' => ['2002:a00:1::1'],
            '6to4 of loopback' => ['2002:7f00:1::1'],
            'documentation 3fff' => ['3fff::1'],
            'unique local fc' => ['fc00::1'],
            'unique local fd' => ['fd00::1'],
            'AWS metadata v6' => ['fd00:ec2::254'],
            'link-local v6' => ['fe80::1'],
            'link-local v6 high' => ['febf:ffff::1'],
            'site-local' => ['fec0::1'],
            'multicast v6' => ['ff02::1'],
        ];
    }

    #[DataProvider('publicAddressProvider')]
    public function testPublicAddressIsAccepted(string $ip): void
    {
        $this->assertTrue(PublicHost::isPublicAddress($ip));
        $this->assertSame([$ip], $this->guard(['bucket.example' => [$ip]])->check('bucket.example'));
    }

    public static function publicAddressProvider(): array
    {
        return [
            'public v4' => ['93.184.216.34'],
            'AWS S3 v4' => ['52.95.110.1'],
            'below 10/8' => ['9.255.255.255'],
            'above 10/8' => ['11.0.0.0'],
            'below CGNAT' => ['100.63.255.255'],
            'above CGNAT' => ['100.128.0.0'],
            'below 172.16/12' => ['172.15.255.255'],
            'above 172.16/12' => ['172.32.0.0'],
            'below benchmark' => ['198.17.255.255'],
            'above benchmark' => ['198.20.0.0'],
            'below multicast' => ['223.255.255.255'],
            'public v6' => ['2600:1f18::1'],
            'AWS S3 v6' => ['2a05:d018::1'],
            'NAT64 of public' => ['64:ff9b::808:808'],
            '6to4 of public' => ['2002:808:808::1'],
        ];
    }

    public function testIPv4MappedPublicAddressIsAccepted(): void
    {
        $this->assertTrue(PublicHost::isPublicAddress('::ffff:8.8.8.8'));
    }

    #[DataProvider('notAnAddressProvider')]
    public function testValueThatIsNotAnAddressIsNotPublic(string $value): void
    {
        $this->assertFalse(PublicHost::isPublicAddress($value));
    }

    public static function notAnAddressProvider(): array
    {
        return ['empty' => [''], 'name' => ['bucket.example'], 'octal' => ['0177.0.0.1'], 'zone id' => ['fe80::1%en0'], 'cidr' => ['8.8.8.0/24']];
    }

    // --- host forms -------------------------------------------------------------

    #[DataProvider('refusedHostProvider')]
    public function testRefusedHostForms(string $host): void
    {
        // Every name resolves to a public address: only the form of the host is under test. A
        // numeric host must be refused even then, because cURL reads 2130706433 as 127.0.0.1 itself.
        $guard = $this->guard(['*' => ['8.8.8.8']]);

        $this->assertRefused($guard, $host);
    }

    public function testUnresolvableHostIsRefused(): void
    {
        $this->assertRefused($this->guard(), 'no-such-host.example');
    }

    public static function refusedHostProvider(): array
    {
        return [
            'localhost' => ['localhost'],
            'localhost upper case' => ['LOCALHOST'],
            'localhost trailing dot' => ['localhost.'],
            'localhost subdomain' => ['a.localhost'],
            'decimal integer' => ['2130706433'],
            'octal dotted' => ['0177.0.0.1'],
            'hex short' => ['0x7f.1'],
            'hex integer' => ['0x7f000001'],
            'octal integer' => ['017700000001'],
            'short dotted' => ['127.1'],
            'zero' => ['0'],
            'leading zeros' => ['127.000.000.001'],
            'loopback trailing dot' => ['127.0.0.1.'],
            'bracketed loopback' => ['[::1]'],
            'unbracketed v6 loopback' => ['::1'],
            'zone id' => ['[fe80::1%25en0]'],
            'empty' => [''],
            'only a dot' => ['.'],
            'space' => ['bucket example'],
        ];
    }

    public function testHostIsLowerCasedAndTrailingDotStrippedBeforeLookup(): void
    {
        $resolver = new FakeHostResolver(['internal.example' => ['10.0.0.1']]);
        $guard = new PublicHost($resolver);

        foreach (['INTERNAL.example', 'internal.example.'] as $host) {
            try {
                $guard->check($host);
                $this->fail("{$host} was accepted");
            } catch (HostNotAllowed) {
            }
        }

        $this->assertSame(['internal.example', 'internal.example'], $resolver->lookups);
    }

    public function testOnePrivateAnswerAmongPublicOnesIsRefused(): void
    {
        $this->assertRefused($this->guard(['bucket.example' => ['8.8.8.8', '10.0.0.1', '2600:1f18::1']]), 'bucket.example');
        $this->assertRefused($this->guard(['bucket.example' => ['8.8.8.8', '::1']]), 'bucket.example');
    }

    public function testAnswerThatIsNotAnAddressIsRefused(): void
    {
        $this->assertRefused($this->guard(['bucket.example' => ['8.8.8.8', 'garbage']]), 'bucket.example');
    }

    public function testPublicAnswersAreReturnedIPv4First(): void
    {
        $answers = $this->guard(['bucket.example' => ['2600:1f18::1', '8.8.8.8']])->check('bucket.example');

        $this->assertSame(['8.8.8.8', '2600:1f18::1'], $answers);
    }

    public function testPublicIpLiteralIsAcceptedWithoutLookup(): void
    {
        $resolver = new FakeHostResolver();
        $guard = new PublicHost($resolver);

        $this->assertSame(['8.8.8.8'], $guard->check('8.8.8.8'));
        $this->assertSame(['2600:1f18::1'], $guard->check('[2600:1f18::1]'));
        $this->assertSame([], $resolver->lookups);
    }

    public function testTrustedAddressIsAccepted(): void
    {
        $guard = $this->guard(['bucket.test' => ['127.0.0.1']], ['127.0.0.1']);

        $this->assertSame(['127.0.0.1'], $guard->check('bucket.test'));
        $this->assertSame(['127.0.0.1'], $guard->check('127.0.0.1'));
        // Trust covers that exact address only.
        $this->assertRefused($guard, '127.0.0.2');
        // And never the localhost names.
        $this->assertRefused($guard, 'localhost');
    }

    // --- urls and pinning -----------------------------------------------------

    public function testCurlOptionsPinTheHostToTheCheckedAddresses(): void
    {
        $guard = $this->guard(['bucket.example' => ['2600:1f18::1', '52.95.110.1']]);

        $this->assertSame(
            [CURLOPT_RESOLVE => ['bucket.example:443:52.95.110.1,[2600:1f18::1]', 'bucket.example.:443:52.95.110.1,[2600:1f18::1]']],
            $guard->curlOptionsFor('https://bucket.example/key.pdf?X-Amz-Signature=x'),
        );
    }

    public function testCurlOptionsUseTheSchemeDefaultPortOrTheExplicitOne(): void
    {
        $guard = $this->guard(['bucket.example' => ['52.95.110.1']]);

        $this->assertSame(['bucket.example:80:52.95.110.1', 'bucket.example.:80:52.95.110.1'], $guard->curlOptionsFor('http://bucket.example/k')[CURLOPT_RESOLVE]);
        $this->assertSame(['bucket.example:9000:52.95.110.1', 'bucket.example.:9000:52.95.110.1'], $guard->curlOptionsFor('HTTPS://Bucket.Example.:9000/k')[CURLOPT_RESOLVE]);
    }

    public function testCurlOptionsAreEmptyForAPublicIpLiteral(): void
    {
        $this->assertSame([], $this->guard()->curlOptionsFor('https://52.95.110.1/k'));
        $this->assertSame([], $this->guard()->curlOptionsFor('https://[2600:1f18::1]:8443/k'));
    }

    #[DataProvider('refusedUrlProvider')]
    public function testRefusedUrls(string $url): void
    {
        $guard = $this->guard(['bucket.example' => ['52.95.110.1'], 'internal.example' => ['10.0.0.1']]);

        $this->expectException(HostNotAllowed::class);
        $guard->curlOptionsFor($url);
    }

    public static function refusedUrlProvider(): array
    {
        return [
            'private host' => ['https://internal.example/k'],
            'userinfo naming a public host' => ['https://bucket.example@internal.example/k'],
            'userinfo with password' => ['https://bucket.example:443@internal.example/k'],
            'metadata literal' => ['http://169.254.169.254/latest/meta-data/'],
            'mapped literal' => ['http://[::ffff:127.0.0.1]/k'],
            'decimal host' => ['http://2130706433/k'],
            'no host' => ['https:///k'],
            'file scheme' => ['file:///etc/passwd'],
            'other scheme' => ['ftp://bucket.example/k'],
            'not a url' => ['bucket.example/k'],
            'malformed' => ['http://[::1/k'],
        ];
    }

    public function testCheckedAddressesComeFromASingleLookup(): void
    {
        $resolver = new FakeHostResolver(['rebind.example' => [['52.95.110.1'], ['10.0.0.1']]]);
        $guard = new PublicHost($resolver);

        $options = $guard->curlOptionsFor('https://rebind.example/k');

        $this->assertSame(['rebind.example:443:52.95.110.1', 'rebind.example.:443:52.95.110.1'], $options[CURLOPT_RESOLVE]);
        $this->assertCount(1, $resolver->lookups);
        // The next lookup answers a private address and is refused.
        $this->expectException(HostNotAllowed::class);
        $guard->curlOptionsFor('https://rebind.example/k');
    }

    public function testRefusalMessageNamesNoHost(): void
    {
        try {
            $this->guard(['internal.example' => ['10.0.0.1']])->check('internal.example');
            $this->fail('accepted');
        } catch (HostNotAllowed $e) {
            $this->assertStringNotContainsString('internal', $e->getMessage());
            $this->assertStringNotContainsString('10.0.0.1', $e->getMessage());
        }
    }
}
