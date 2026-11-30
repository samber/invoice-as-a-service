<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PaymentLinkValidationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // `active_url` stays in the rule chain; fake DNS so every hostname resolves and the cases
        // below exercise the URL shape only.
        Validator::fakeDnsLookups();
    }

    protected function tearDown(): void
    {
        Validator::fakeDnsLookups(false);
        parent::tearDown();
    }

    private function payload(array $override = []): array
    {
        return array_replace_recursive([
            'id' => 'INV-1',
            'currency' => 'EUR',
            'lang' => 'en',
            'date' => 1700000000,
            'due_date' => 1702592000,
            'items' => [
                ['title' => 'Consulting', 'price' => 100, 'quantity' => 2, 'tax' => 20],
            ],
            'customer' => ['summary' => 'Customer Inc', 'address_line_1' => '1 Customer street'],
            'company' => ['summary' => 'Company Inc', 'address_line_1' => '1 Company street'],
        ], $override);
    }

    public static function validLinks(): array
    {
        return [
            'https' => ['https://example.com/pay'],
            'uppercase scheme' => ['HTTPS://example.com/pay'],
            'port' => ['https://example.com:8443/pay'],
            'path query fragment' => ['https://example.com/pay/42?x=1&y=%0d%0a#top'],
            'punycode' => ['https://xn--mnchen-3ya.example/pay'],
        ];
    }

    #[DataProvider('validLinks')]
    public function testAcceptsPlainHttpsLinks(string $link): void
    {
        $this->postJson('/api/invoice/generate', $this->payload(['payment_link' => $link]))
            ->assertStatus(201);
    }

    public static function refusedLinks(): array
    {
        return [
            'http' => ['http://example.com/pay'],
            'http uppercase' => ['HTTP://example.com/pay'],
            'http with port 443' => ['http://example.com:443/pay'],
            'httpss' => ['httpss://example.com/pay'],
            'missing colon' => ['https//example.com/pay'],
            'hxxps' => ['hxxps://example.com/pay'],
            'javascript' => ['javascript://example.com/%0Aalert(1)'],
            'javascript mixed case' => ['JaVaScRiPt://example.com/%0Aalert(1)'],
            'javascript no slashes' => ['javascript:alert(1)'],
            'newline in scheme' => ["java\nscript://example.com/%0Aalert(1)"],
            'data' => ['data://example.com/text/html,hi'],
            'file' => ['file://example.com/etc/passwd'],
            'ftp' => ['ftp://example.com/file'],
            'mailto' => ['mailto:someone@example.com'],
            'protocol relative' => ['//example.com/pay'],
            'scheme less' => ['example.com/pay'],
            'userinfo' => ['https://user@example.com/pay'],
            'userinfo with password' => ['https://user:pass@example.com/pay'],
            'userinfo lookalike' => ['https://paypal.com@evil.example/'],
            'backslash at sign' => ['https://good.example\@evil.example'],
            'encoded crlf in host' => ['https://good.example%0d%0a.evil/'],
            'space in host' => ['https://exa mple.com/'],
            'space in path' => ['https://example.com/a b'],
            'nul byte' => ["https://example.com/pa\0y"],
            'backslashes' => ['https:\\\\example.com/pay'],
            'unicode host' => ['https://münchen.example/pay'],
            'ipv6 literal' => ['https://[::1]/pay'],
        ];
    }

    #[DataProvider('refusedLinks')]
    public function testRefusesOtherLinks(string $link): void
    {
        $this->postJson('/api/invoice/generate', $this->payload(['payment_link' => $link]))
            ->assertStatus(422)
            ->assertJsonStructure(['payment_link']);
    }

    public function testAcceptsLinkOfExactlyMaxLength(): void
    {
        $prefix = 'https://example.com/';
        $link = $prefix . str_repeat('a', 2048 - strlen($prefix));
        $this->assertSame(2048, strlen($link));

        $this->postJson('/api/invoice/generate', $this->payload(['payment_link' => $link]))
            ->assertStatus(201);
    }

    public function testRefusesLinkOneCharacterOverMaxLength(): void
    {
        $prefix = 'https://example.com/';
        $link = $prefix . str_repeat('a', 2049 - strlen($prefix));
        $this->assertSame(2049, strlen($link));

        $this->postJson('/api/invoice/generate', $this->payload(['payment_link' => $link]))
            ->assertStatus(422)
            ->assertJsonStructure(['payment_link']);
    }

    public function testNullOmittedAndEmptyLinksStayValid(): void
    {
        $this->postJson('/api/invoice/generate', $this->payload(['payment_link' => null]))->assertStatus(201);
        $this->postJson('/api/invoice/generate', $this->payload())->assertStatus(201);
        $this->postJson('/api/invoice/generate', $this->payload(['payment_link' => '']))->assertStatus(201);
    }

    public function testNonStringLinksGive422Not500(): void
    {
        foreach ([['https://example.com'], 123, true, ['a' => 'b']] as $value) {
            $this->postJson('/api/invoice/generate', ['payment_link' => $value] + $this->payload())
                ->assertStatus(422)
                ->assertJsonStructure(['payment_link']);
        }
    }

    public function testUnresolvableHostIsStillRefused(): void
    {
        Validator::fakeDnsLookups(false);

        $this->postJson('/api/invoice/generate', $this->payload(['payment_link' => 'https://no-such-host.invalid/pay']))
            ->assertStatus(422)
            ->assertJsonStructure(['payment_link']);
    }
}
