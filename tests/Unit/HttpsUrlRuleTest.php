<?php

namespace Tests\Unit;

use App\Rules\HttpsUrl;
use Tests\TestCase;

class HttpsUrlRuleTest extends TestCase
{
    private function passes($value): bool
    {
        return (new HttpsUrl())->passes('payment_link', $value);
    }

    public function testAcceptsPlainHttpsUrls(): void
    {
        $valid = [
            'https://example.com',
            'https://example.com/',
            'HTTPS://EXAMPLE.COM/pay',
            'HtTpS://example.com/pay',
            'https://example.com:8443/pay',
            'https://example.com:65535/',
            'https://example.com/a/b?x=1&y=2#frag',
            'https://example.com?x=1',
            'https://example.com#frag',
            // Encoded characters stay legal in path and query.
            'https://example.com/a%20b',
            'https://example.com/pay?note=%0d%0a%00',
            'https://example.com/pay?next=https://other.example/%0A',
            // An at sign after the authority is not userinfo.
            'https://example.com/@user',
            'https://example.com/?email=a@b.example',
            // IDN hosts must be sent as punycode.
            'https://xn--mnchen-3ya.example/pay',
            'https://sub-domain.example.co.uk/pay',
            'https://under_score.example/pay',
        ];

        foreach ($valid as $url) {
            $this->assertTrue($this->passes($url), $url);
        }
    }

    public function testRejectsHttpAndOtherSchemes(): void
    {
        $invalid = [
            'http://example.com',
            'http://example.com/pay',
            'HTTP://example.com',
            'HtTp://example.com/pay',
            'http://example.com:443',
            'http://example.com:443/pay',
            'httpss://example.com',
            'https//example.com',
            'hxxps://example.com',
            'javascript://example.com/%0Aalert(1)',
            'javascript:alert(1)',
            'JaVaScRiPt:alert(1)',
            "java\nscript:alert(1)",
            "java\tscript://example.com/%0Aalert(1)",
            "java\rscript:alert(1)",
            'data://example.com/text/html,hi',
            'data:text/html,<script>alert(1)</script>',
            'file://example.com/etc/passwd',
            'file:///etc/passwd',
            'ftp://example.com/file',
            'mailto:someone@example.com',
            'tel:+33123456789',
            'gopher://example.com/',
            'blob:https://example.com/0a0a0a0a',
            'vbscript:msgbox(1)',
            'https+evil://example.com',
            'xhttps://example.com',
            'httpsx://example.com',
        ];

        foreach ($invalid as $url) {
            $this->assertFalse($this->passes($url), $url);
        }
    }

    public function testRejectsMalformedAuthority(): void
    {
        $invalid = [
            'example.com',
            'example.com/pay',
            '//example.com',
            '//example.com/pay',
            'https:example.com',
            'https:/example.com',
            'https:///',
            'https:///example.com',
            'https://',
            'https:',
            '/pay',
            '',
            'https://example.com:',
            'https://example.com:/pay',
            'https://example.com:65536/',
            'https://example.com:0/',
            'https://example.com:80:80/',
            'https://:80/',
            'https://.example.com/',
            'https://[::1]/',
            'https://[::1]:8443/',
            'https://münchen.example/pay',
            'https://exa(mple.com/',
            'https://exa,mple.com/',
        ];

        foreach ($invalid as $url) {
            $this->assertFalse($this->passes($url), var_export($url, true));
        }
    }

    public function testRejectsUserinfo(): void
    {
        $invalid = [
            'https://user@example.com',
            'https://user:pass@example.com/pay',
            'https://:pass@example.com/',
            'https://@example.com/',
            'https://paypal.com@evil.example/',
            'https://paypal.com:443@evil.example/',
            'https://good.example\@evil.example',
            'https://good.example%40evil.example/',
            'https://user@example.com:80/',
        ];

        foreach ($invalid as $url) {
            $this->assertFalse($this->passes($url), $url);
        }
    }

    public function testRejectsEncodedCharactersInHost(): void
    {
        $invalid = [
            'https://good.example%0d%0a.evil/',
            'https://good.example%0D%0A.evil/',
            'https://good.example%0a/',
            'https://good.example%00/',
            'https://good%2eexample/',
            'https://%67ood.example/',
            'https://example.com%/',
        ];

        foreach ($invalid as $url) {
            $this->assertFalse($this->passes($url), $url);
        }
    }

    public function testRejectsWhitespaceAndControlCharacters(): void
    {
        $invalid = [
            ' https://example.com',
            'https://example.com ',
            "\thttps://example.com",
            "https://example.com\n",
            "https://example.com\r\n",
            "https://exa\nmple.com",
            'https://exa mple.com',
            'https://example.com/a b',
            'https://example.com/pay?x=a b',
            'https://example.com/#a b',
            "https://example.com\0",
            "https://exa\0mple.com",
            "https://example.com/pa\0y",
            "https://example.com/pa\x07y",
            "https://example.com/pa\x7fy",
            // Unicode spaces and invisible format characters.
            "https://example.com/a\u{00A0}b",
            "https://example.com/a\u{2028}b",
            "https://example.com/a\u{200B}b",
            "https://exa\u{200B}mple.com/",
            // Invalid UTF-8.
            "https://example.com/\xff",
        ];

        foreach ($invalid as $url) {
            $this->assertFalse($this->passes($url), var_export($url, true));
        }
    }

    public function testRejectsBackslashes(): void
    {
        $invalid = [
            'https:\\\\example.com',
            'https:\\example.com',
            'https:/\\example.com',
            'https://example.com\\pay',
            'https://example.com/pay\\x',
            'https://example.com/pay?x=\\',
        ];

        foreach ($invalid as $url) {
            $this->assertFalse($this->passes($url), $url);
        }
    }

    public function testRejectsNonStrings(): void
    {
        foreach ([null, 123, 1.5, true, false, ['https://example.com'], new \stdClass()] as $value) {
            $this->assertFalse($this->passes($value));
        }
    }

    public function testMessageDescribesTheRule(): void
    {
        $message = (new HttpsUrl())->message();

        $this->assertStringContainsString('https', $message);
        $this->assertStringContainsString(':attribute', $message);
    }
}
