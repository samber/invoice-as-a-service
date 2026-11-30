<?php

namespace Tests\Unit;

use App\Helpers\ImageVerifier;
use App\Helpers\SizeLimitedStream;
use App\Rules\Base64Image;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\LogoFixtures;
use Tests\TestCase;

class ImageVerifierTest extends TestCase
{
    public static function accepted(): array
    {
        return [
            'png' => [LogoFixtures::png(3, 5), 'image/png'],
            'jpeg' => [LogoFixtures::gd('jpeg'), 'image/jpeg'],
            'gif' => [LogoFixtures::gd('gif'), 'image/gif'],
            'bmp' => [LogoFixtures::gd('bmp'), 'image/bmp'],
            '1x1' => [LogoFixtures::png(1, 1), 'image/png'],
            '2000x2000' => [LogoFixtures::png(2000, 2000), 'image/png'],
            'png with trailing svg' => [LogoFixtures::png(3, 5) . LogoFixtures::svg(), 'image/png'],
        ];
    }

    #[DataProvider('accepted')]
    public function testAcceptsRasterImages(string $bytes, string $mime): void
    {
        $this->assertSame($mime, ImageVerifier::mimeType($bytes));
    }

    public static function refused(): array
    {
        $webp = function (): string {
            $image = imagecreatetruecolor(2, 2);
            ob_start();
            imagewebp($image);

            return ob_get_clean();
        };

        return [
            'svg' => [LogoFixtures::svg()],
            'svg then png' => [LogoFixtures::svg() . LogoFixtures::png(3, 5)],
            'html' => [LogoFixtures::html()],
            'webp' => [$webp()],
            'empty' => [''],
            'png signature only' => ["\x89PNG\r\n\x1a\n"],
            'png header without pixels' => [substr(LogoFixtures::png(300, 300), 0, 60)],
            '2001 wide' => [LogoFixtures::png(2001, 2000)],
            '2001 tall' => [LogoFixtures::png(2000, 2001)],
            'zero width' => [LogoFixtures::png(0, 5)],
            'pdf' => ["%PDF-1.4\n%%EOF"],
        ];
    }

    #[DataProvider('refused')]
    public function testRefusesEverythingElse(string $bytes): void
    {
        $this->assertNull(ImageVerifier::mimeType($bytes));
    }

    #[DataProvider('refused')]
    public function testBase64ImageRefusesTheSameBytes(string $bytes): void
    {
        $rule = new Base64Image(['png', 'jpg', 'jpeg', 'gif', 'bmp']);

        $this->assertFalse($rule->passes('company.logo_b64', 'data:image/png;base64,' . base64_encode($bytes)));
    }

    public function testSizeLimitedStreamKeepsUpToTheLimit(): void
    {
        $stream = new SizeLimitedStream(5);
        $stream->write('abc');
        $stream->write('de');

        $this->assertFalse($stream->exceeded());
        $this->assertSame('abcde', (string) $stream);

        try {
            $stream->write('f');
            $this->fail('The sixth byte was written.');
        } catch (\RuntimeException) {
        }
        $this->assertTrue($stream->exceeded());
        $this->assertSame('abcde', (string) $stream);
    }
}
