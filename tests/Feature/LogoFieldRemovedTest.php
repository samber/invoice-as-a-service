<?php

namespace Tests\Feature;

use App\Rules\PublicHttpUrl;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * company.logo no longer exists. A request that still sends it must fail on that field instead of
 * producing an invoice without the logo the caller expected.
 */
class LogoFieldRemovedTest extends TestCase
{
    private const ENDPOINT = '/api/invoice/generate';

    // A minimal 1x1 PNG, so a valid logo_b64 sits next to the removed field.
    private const PNG_B64 = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';

    protected function setUp(): void
    {
        parent::setUp();
        // logo_url must look public to the validator: keep the lookup offline.
        PublicHttpUrl::resolveUsing(fn (string $host) => ['93.184.216.34']);
    }

    protected function tearDown(): void
    {
        PublicHttpUrl::resolveUsing(null);
        parent::tearDown();
    }

    private function payload(array $company): array
    {
        return [
            'id' => 'INV-1',
            'currency' => 'EUR',
            'lang' => 'en',
            'date' => 1700000000,
            'due_date' => 1702592000,
            'items' => [['title' => 'Consulting', 'price' => 100, 'quantity' => 2, 'tax' => 20]],
            'customer' => ['summary' => 'Customer Inc', 'address_line_1' => '1 Customer street'],
            'company' => ['summary' => 'Company Inc', 'address_line_1' => '1 Company street'] + $company,
        ];
    }

    private function assertLogoRefused(TestResponse $response): void
    {
        $response->assertStatus(422);
        $errors = $response->json();
        $this->assertSame(['company.logo'], array_keys($errors), json_encode($errors));
        $message = implode(' ', $errors['company.logo']);
        $this->assertStringContainsString('company.logo_url', $message);
        $this->assertStringContainsString('company.logo_b64', $message);
    }

    public static function removedFieldValues(): array
    {
        return [
            'public url' => ['https://cdn.example/logo.png'],
            'data uri' => ['data:image/png;base64,iVBORw0KGgo='],
            'svg data uri' => ['data:image/svg+xml;base64,PHN2Zy8+'],
            'local path' => ['/etc/passwd'],
            'number' => [123],
            'boolean' => [true],
            'array' => [['https://cdn.example/logo.png']],
        ];
    }

    #[DataProvider('removedFieldValues')]
    public function testRefusesCompanyLogo($value): void
    {
        $this->assertLogoRefused($this->postJson(self::ENDPOINT, $this->payload(['logo' => $value])));
    }

    public function testRefusesCompanyLogoNextToAValidReplacement(): void
    {
        $this->assertLogoRefused($this->postJson(self::ENDPOINT, $this->payload([
            'logo' => 'https://cdn.example/logo.png',
            'logo_b64' => self::PNG_B64,
        ])));
    }

    public static function emptyValues(): array
    {
        // Laravel trims strings and turns "" into null before validation, so these all mean "no
        // value": nothing is lost.
        return ['null' => [null], 'empty string' => [''], 'single space' => [' ']];
    }

    #[DataProvider('emptyValues')]
    public function testAcceptsAnEmptyCompanyLogo($value): void
    {
        $this->postJson(self::ENDPOINT, $this->payload(['logo' => $value]))
            ->assertStatus(201)
            ->assertHeader('Content-Type', 'application/pdf');
    }

    public function testLogoB64AloneStillRenders(): void
    {
        $this->postJson(self::ENDPOINT, $this->payload(['logo_b64' => self::PNG_B64]))
            ->assertStatus(201)
            ->assertHeader('Content-Type', 'application/pdf');
    }
}
