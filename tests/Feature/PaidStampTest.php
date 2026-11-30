<?php

namespace Tests\Feature;

use App\Helpers\PDF;
use Tests\TestCase;

/**
 * The "paid" stamp is a local file under public/img. Dompdf only reads local files below its
 * chroot, so the chroot must contain that directory and nothing wider.
 */
class PaidStampTest extends TestCase
{
    // Directory of images that exist in the repository but must stay unreadable by Dompdf.
    private const OUTSIDE_IMAGE = __DIR__ . '/../../apple-logo.png';

    private ?string $tempImage = null;

    protected function tearDown(): void
    {
        if ($this->tempImage !== null && file_exists($this->tempImage)) {
            unlink($this->tempImage);
        }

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

    // Image XObjects in the PDF; a PNG with an alpha channel adds a second one for its soft mask.
    private function imageCount(string $pdf): int
    {
        return preg_match_all('#/Subtype\s*/Image\b#', $pdf);
    }

    private function generate(array $override = []): string
    {
        $response = $this->postJson('/api/invoice/generate', $this->payload($override));
        $response->assertStatus(201);

        return $response->getContent();
    }

    // Renders through the PDF helper directly, so the logo bypasses the request validation.
    private function renderWithLogo(string $logo): string
    {
        $data = $this->payload(['company' => ['logo_url' => $logo]]);
        $item = $data['items'][0] + ['total' => 200];

        return (new PDF(
            $data['id'], $data['currency'], $data['lang'], '14 Nov 2023', '15 Dec 2023', false, null, null, null,
            [$item], $data['customer'], $data['company'], 200, 40, 240
        ))->build('default');
    }

    private function copyImageToTemp(): string
    {
        $this->tempImage = sys_get_temp_dir() . '/paid-stamp-test-' . bin2hex(random_bytes(4)) . '.png';
        $this->assertTrue(copy(self::OUTSIDE_IMAGE, $this->tempImage));

        return $this->tempImage;
    }

    public function testPaidInvoiceEmbedsTheStamp(): void
    {
        $unpaid = $this->generate();
        $paid = $this->generate(['paid' => true]);

        $this->assertSame(0, $this->imageCount($unpaid), 'no logo and no stamp means no image');
        $this->assertGreaterThan(0, $this->imageCount($paid), 'the paid stamp is missing from the PDF');
    }

    public function testExplicitlyUnpaidInvoiceHasNoStamp(): void
    {
        $this->assertSame(0, $this->imageCount($this->generate(['paid' => false])));
    }

    public function testStampIsAddedOnTopOfTheLogo(): void
    {
        $logo = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';
        $withLogo = $this->generate(['company' => ['logo_b64' => $logo]]);
        $withBoth = $this->generate(['company' => ['logo_b64' => $logo], 'paid' => true]);

        $this->assertGreaterThan($this->imageCount($withLogo), $this->imageCount($withBoth));
    }

    public function testTextStillRendersWithItsFonts(): void
    {
        $pdf = $this->generate(['paid' => true]);

        $this->assertStringContainsString('/BaseFont', $pdf);
        $this->assertStringContainsString('DejaVu', $pdf);
    }

    public function testLogoInsideTheRepositoryButOutsideTheStampDirectoryIsNotEmbedded(): void
    {
        $path = realpath(self::OUTSIDE_IMAGE);
        $this->assertNotFalse($path);

        $this->assertSame(0, $this->imageCount($this->renderWithLogo($path)));
        $this->assertSame(0, $this->imageCount($this->renderWithLogo('file://' . $path)));
    }

    public function testLogoInTheTempDirectoryIsNotEmbedded(): void
    {
        $path = $this->copyImageToTemp();

        $this->assertSame(0, $this->imageCount($this->renderWithLogo($path)));
        $this->assertSame(0, $this->imageCount($this->renderWithLogo('file://' . $path)));
    }

    public function testLogoReachedThroughDotDotFromTheStampDirectoryIsNotEmbedded(): void
    {
        $path = public_path('img') . '/../../apple-logo.png';

        $this->assertSame(0, $this->imageCount($this->renderWithLogo($path)));
    }

    public function testPositiveControlStampDirectoryImageIsEmbeddedAsLogo(): void
    {
        $this->assertGreaterThan(0, $this->imageCount($this->renderWithLogo(public_path('img/paid.png'))));
    }
}
