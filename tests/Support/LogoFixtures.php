<?php

namespace Tests\Support;

/**
 * Image bytes for the logo tests, built in memory.
 */
final class LogoFixtures
{
    private function __construct()
    {
    }

    /**
     * PNG whose pixel data is all zeros, deflated row by row: a large canvas costs little. When
     * $totalBytes is set, a tEXt chunk pads the file to exactly that size.
     */
    public static function png(int $width, int $height, ?int $totalBytes = null): string
    {
        $chunk = fn (string $type, string $data) => pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
        $row = str_repeat("\0", 1 + $width * 4);
        $deflate = deflate_init(ZLIB_ENCODING_DEFLATE);
        $pixels = '';
        for ($y = 0; $y < $height; $y++) {
            $pixels .= deflate_add($deflate, $row, ZLIB_NO_FLUSH);
        }
        $pixels .= deflate_add($deflate, '', ZLIB_FINISH);

        $build = fn (string $extra) => "\x89PNG\r\n\x1a\n"
            . $chunk('IHDR', pack('NNCCCCC', $width, $height, 8, 6, 0, 0, 0))
            . $extra
            . $chunk('IDAT', $pixels)
            . $chunk('IEND', '');

        if ($totalBytes === null) {
            return $build('');
        }

        // A chunk adds 12 bytes around its data.
        $padding = $totalBytes - strlen($build('')) - 12;
        $png = $build($chunk('tEXt', 'Comment' . "\0" . str_repeat('a', $padding - 8)));
        if (strlen($png) !== $totalBytes) {
            throw new \LogicException('The padded PNG is ' . strlen($png) . " bytes, not {$totalBytes}.");
        }

        return $png;
    }

    /** @param 'jpeg'|'gif'|'bmp' $format */
    public static function gd(string $format, int $width = 4, int $height = 3): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, imagecolorallocate($image, 200, 30, 30));
        ob_start();
        match ($format) {
            'jpeg' => imagejpeg($image),
            'gif' => imagegif($image),
            'bmp' => imagebmp($image),
        };

        return ob_get_clean();
    }

    public static function svg(): string
    {
        return '<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" width="10" height="10">'
            . '<image xlink:href="http://169.254.169.254/latest/meta-data/" width="10" height="10"/></svg>';
    }

    public static function html(): string
    {
        return '<!DOCTYPE html><html><body><img src="http://169.254.169.254/latest/meta-data/"></body></html>';
    }
}
