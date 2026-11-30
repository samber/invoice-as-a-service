<?php

namespace Tests\Unit;

use App\Rules\PublicHttpUrl;
use Tests\TestCase;

class PublicHttpUrlRuleTest extends TestCase
{
    private const PUBLIC_IP = '93.184.216.34';
    private const PUBLIC_IPV6 = '2606:2800:220:1:248:1893:25c8:1946';

    /** Fake DNS zone: hostname => addresses. An unknown host has no record. */
    private const ZONE = [
        'public.example' => [self::PUBLIC_IP],
        'public-v6.example' => [self::PUBLIC_IPV6],
        'public-dual.example' => [self::PUBLIC_IP, self::PUBLIC_IPV6],
        'loopback.example' => ['127.0.0.1'],
        'loopback-v6.example' => ['::1'],
        'private.example' => ['10.0.0.5'],
        'private-172.example' => ['172.16.0.1'],
        'private-192.example' => ['192.168.1.1'],
        'private-v6.example' => ['fd00::1'],
        'metadata.example' => ['169.254.169.254'],
        'unspecified.example' => ['0.0.0.0'],
        // One public and one internal record: the fetch may pick either one.
        'mixed.example' => [self::PUBLIC_IP, '10.0.0.5'],
        'mixed-v6.example' => [self::PUBLIC_IPV6, '::1'],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        // DNS names are case-insensitive.
        PublicHttpUrl::resolveUsing(fn (string $host) => self::ZONE[strtolower($host)] ?? []);
    }

    protected function tearDown(): void
    {
        PublicHttpUrl::resolveUsing(null);
        parent::tearDown();
    }

    private function passes($value): bool
    {
        return (new PublicHttpUrl())->passes('company.logo_url', $value);
    }

    public function testAcceptsPublicHttpAndHttpsUrls(): void
    {
        $valid = [
            'http://public.example/logo.png',
            'https://public.example/logo.png',
            'HTTPS://PUBLIC.EXAMPLE/logo.png',
            'HtTpS://public.example/logo.png',
            'https://public.example:8443/a/b.png?x=1&y=2#frag',
            'https://public-v6.example/logo.png',
            'https://public-dual.example/logo.png',
            // A public IPv4 literal needs no lookup.
            'http://' . self::PUBLIC_IP . '/logo.png',
            'https://' . self::PUBLIC_IP . ':8443/logo.png',
        ];

        foreach ($valid as $url) {
            $this->assertTrue($this->passes($url), $url);
        }
    }

    public function testRejectsHostsResolvingToInternalAddresses(): void
    {
        $invalid = [
            'https://loopback.example/logo.png',
            'https://loopback-v6.example/logo.png',
            'https://private.example/logo.png',
            'https://private-172.example/logo.png',
            'https://private-192.example/logo.png',
            'https://private-v6.example/logo.png',
            'https://metadata.example/latest/meta-data/',
            'https://unspecified.example/logo.png',
        ];

        foreach ($invalid as $url) {
            $this->assertFalse($this->passes($url), $url);
        }
    }

    public function testRejectsHostWhenAnyRecordIsInternal(): void
    {
        $this->assertFalse($this->passes('https://mixed.example/logo.png'));
        $this->assertFalse($this->passes('https://mixed-v6.example/logo.png'));
    }

    public function testRejectsInternalIpLiterals(): void
    {
        $invalid = [
            'http://127.0.0.1/logo.png',
            'http://127.0.0.1:8080/logo.png',
            'http://127.1.2.3/',
            'http://0.0.0.0/',
            'http://10.0.0.1/',
            'http://172.16.0.1/',
            'http://172.31.255.255/',
            'http://192.168.0.1/',
            // Cloud metadata endpoint (link-local).
            'http://169.254.169.254/latest/meta-data/',
            'http://169.254.169.254:80/computeMetadata/v1/',
            'http://[::1]/logo.png',
            'http://[::1]:8080/logo.png',
            'http://[fd00::1]/logo.png',
            'http://[fe80::1]/logo.png',
        ];

        foreach ($invalid as $url) {
            $this->assertFalse($this->passes($url), $url);
        }
    }

    public function testRejectsAlternativeIpNotations(): void
    {
        // Not dotted-quad IPs for filter_var, and no DNS record: refused because nothing resolves.
        $invalid = [
            'http://2130706433/',        // 127.0.0.1 as a decimal integer
            'http://0x7f000001/',        // hexadecimal
            'http://0x7f.0.0.1/',
            'http://017700000001/',      // octal
            'http://0177.0.0.1/',
            'http://127.1/',             // shortened
            'http://127.0.1/',
        ];

        foreach ($invalid as $url) {
            $this->assertFalse($this->passes($url), $url);
        }
    }

    public function testRejectsHostWithoutDnsRecord(): void
    {
        $this->assertFalse($this->passes('https://does-not-resolve.example/logo.png'));
        $this->assertFalse($this->passes('https://localhost/logo.png'));
    }

    public function testRejectsNonHttpSchemes(): void
    {
        $invalid = [
            'file:///etc/passwd',
            'file://public.example/etc/passwd',
            'php://filter/resource=/etc/passwd',
            'phar://public.example/logo.phar',
            'gopher://public.example/',
            'ftp://public.example/logo.png',
            'dict://public.example:11211/',
            'ldap://public.example/',
            'data:image/png;base64,iVBORw0KGgo=',
            'data://public.example/image/png;base64,iVBORw0KGgo=',
            'javascript:alert(1)',
            'ssh://public.example/',
            'https+evil://public.example/logo.png',
            'xhttps://public.example/logo.png',
        ];

        foreach ($invalid as $url) {
            $this->assertFalse($this->passes($url), $url);
        }
    }

    public function testRejectsUrlsWithoutSchemeOrHost(): void
    {
        $invalid = [
            'public.example/logo.png',
            '//public.example/logo.png',
            '/logo.png',
            'logo.png',
            'http://',
            'https:///logo.png',
            'https:',
            'http:public.example',
            'http:/public.example',
            '',
        ];

        foreach ($invalid as $url) {
            $this->assertFalse($this->passes($url), var_export($url, true));
        }
    }

    public function testChecksTheHostThatIsFetchedNotTheUserinfo(): void
    {
        // The text before `@` is credentials: only the part after it is the host that is contacted.
        $this->assertFalse($this->passes('http://public.example@127.0.0.1/logo.png'));
        $this->assertFalse($this->passes('http://public.example:80@10.0.0.1/logo.png'));
        $this->assertFalse($this->passes('http://user:pass@private.example/logo.png'));
    }

    public function testRejectsNonStrings(): void
    {
        foreach ([null, 123, 1.5, true, false, [], ['https://public.example/logo.png'], new \stdClass()] as $value) {
            $this->assertFalse($this->passes($value));
        }
    }

    public function testResolverIsCalledWithTheUrlHost(): void
    {
        $seen = [];
        PublicHttpUrl::resolveUsing(function (string $host) use (&$seen) {
            $seen[] = $host;

            return [self::PUBLIC_IP];
        });

        $this->assertTrue($this->passes('https://Logo.Public.example:8443/a.png?x=1'));
        $this->assertSame(['Logo.Public.example'], $seen);
    }

    public function testMessageDescribesTheRule(): void
    {
        $message = (new PublicHttpUrl())->message();

        $this->assertStringContainsString('public', $message);
        $this->assertStringContainsString(':attribute', $message);
    }
}
