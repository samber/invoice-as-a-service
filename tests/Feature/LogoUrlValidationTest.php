<?php

namespace Tests\Feature;

use App\Rules\PublicHttpUrl;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * company.logo and company.logo_url are fetched server-side by Dompdf, so the API must refuse
 * any URL that does not point to a public http(s) resource (SSRF).
 *
 * Every request carries a deliberately invalid `lang`: it always stops at validation, so an
 * accepted URL shows up as "no error on the logo field" instead of an expensive render or a
 * real outbound fetch.
 */
class LogoUrlValidationTest extends TestCase
{
    private const ENDPOINT = '/api/invoice/generate';

    private const ZONE = [
        'cdn.example' => ['93.184.216.34'],
        'internal.example' => ['10.0.0.5'],
        'metadata.example' => ['169.254.169.254'],
        'rebind.example' => ['93.184.216.34', '127.0.0.1'],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.default' => 'array']);
        PublicHttpUrl::resolveUsing(fn (string $host) => self::ZONE[$host] ?? []);
    }

    protected function tearDown(): void
    {
        PublicHttpUrl::resolveUsing(null);
        parent::tearDown();
    }

    public static function logoFields(): array
    {
        return ['logo' => ['logo'], 'logo_url' => ['logo_url']];
    }

    public static function publicUrls(): array
    {
        return [
            'https' => ['https://cdn.example/logo.png'],
            'http' => ['http://cdn.example/logo.png'],
            'port and query' => ['https://cdn.example:8443/a/logo.png?v=2'],
            'public ip literal' => ['http://93.184.216.34/logo.png'],
        ];
    }

    public static function refusedUrls(): array
    {
        return [
            'loopback ip' => ['http://127.0.0.1/logo.png'],
            'loopback ipv6' => ['http://[::1]/logo.png'],
            'private ip' => ['http://10.0.0.1/logo.png'],
            'private ip 192.168' => ['http://192.168.1.1/logo.png'],
            'metadata ip' => ['http://169.254.169.254/latest/meta-data/'],
            'host resolving to private ip' => ['https://internal.example/logo.png'],
            'host resolving to metadata ip' => ['https://metadata.example/latest/meta-data/'],
            'host with a public and a loopback record' => ['https://rebind.example/logo.png'],
            'host without record' => ['https://does-not-resolve.example/logo.png'],
            'decimal ip' => ['http://2130706433/'],
            'userinfo in front of an internal host' => ['http://cdn.example@127.0.0.1/logo.png'],
            'file scheme' => ['file:///etc/passwd'],
            'php scheme' => ['php://filter/resource=/etc/passwd'],
            'gopher scheme' => ['gopher://cdn.example/'],
            'ftp scheme' => ['ftp://cdn.example/logo.png'],
            'data uri' => ['data:image/png;base64,iVBORw0KGgo='],
            'no scheme' => ['cdn.example/logo.png'],
            'scheme relative' => ['//cdn.example/logo.png'],
        ];
    }

    private function payload(string $field, $value): array
    {
        return [
            'id' => 'INV-1',
            'currency' => 'EUR',
            'lang' => 'fr',
            'date' => 1700000000,
            'due_date' => 1702592000,
            'items' => [
                ['title' => 'Consulting', 'price' => 100, 'quantity' => 2, 'tax' => 20],
            ],
            'customer' => ['summary' => 'Customer Inc', 'address_line_1' => '1 Customer street'],
            'company' => ['summary' => 'Company Inc', 'address_line_1' => '1 Company street', $field => $value],
        ];
    }

    private function validate(string $field, $value): TestResponse
    {
        $response = $this->postJson(self::ENDPOINT, $this->payload($field, $value));
        $response->assertStatus(422);
        $this->assertArrayHasKey('lang', $response->json());

        return $response;
    }

    #[DataProvider('logoFields')]
    public function testAcceptsPublicUrls(string $field): void
    {
        foreach (self::publicUrls() as $name => [$url]) {
            $errors = $this->validate($field, $url)->json();

            $this->assertArrayNotHasKey("company.$field", $errors, "$field: $name ($url)");
        }
    }

    #[DataProvider('logoFields')]
    public function testRefusesUrlsThatAreNotPublicHttp(string $field): void
    {
        foreach (self::refusedUrls() as $name => [$url]) {
            $errors = $this->validate($field, $url)->json();

            $this->assertArrayHasKey("company.$field", $errors, "$field: $name ($url)");
            $this->assertStringContainsString('public http(s) URL', implode(' ', $errors["company.$field"]), "$field: $name");
        }
    }

    #[DataProvider('logoFields')]
    public function testLogoStaysOptional(string $field): void
    {
        $this->assertArrayNotHasKey("company.$field", $this->validate($field, null)->json());
    }

    #[DataProvider('logoFields')]
    public function testRefusesNonStringValues(string $field): void
    {
        foreach ([123, true, ['https://cdn.example/logo.png']] as $value) {
            $this->assertArrayHasKey("company.$field", $this->validate($field, $value)->json(), json_encode($value));
        }
    }

    #[DataProvider('logoFields')]
    public function testRefusesTheEmptyString(string $field): void
    {
        // Laravel turns "" into null before validation (ConvertEmptyStringsToNull): the field is
        // then simply absent and the template shows no logo, so nothing is fetched.
        $this->assertArrayNotHasKey("company.$field", $this->validate($field, '')->json());
    }

    public function testOtherLogoFieldsAreNotAffected(): void
    {
        $response = $this->postJson(self::ENDPOINT, array_replace_recursive($this->payload('logo_url', 'https://cdn.example/a.png'), [
            'company' => ['logo_b64' => 'data:image/png;base64,' . base64_encode('not an image')],
        ]));

        $response->assertStatus(422);
        $this->assertArrayNotHasKey('company.logo_url', $response->json());
        $this->assertArrayHasKey('company.logo_b64', $response->json());
    }
}
