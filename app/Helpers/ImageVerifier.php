<?php

namespace App\Helpers;

/**
 * Decides whether bytes are a logo Dompdf may draw: a PNG, JPEG, GIF or BMP image of bounded size.
 * The bytes alone decide the type. A file extension, a data URI prefix or a Content-Type header is
 * never trusted. SVG is refused: Dompdf draws it as a document that can load other files and URLs.
 */
final class ImageVerifier
{
    // Dompdf decodes a PNG with an alpha channel pixel by pixel in PHP: cost grows with width x height
    // (a 6000x6000 image took about 10 s), so the canvas is bounded.
    public const MAX_DIMENSION_PX = 2000;

    // MIME type reported by finfo => image type getimagesizefromstring must agree on. libmagic names
    // BMP "image/bmp" or "image/x-ms-bmp" depending on its version.
    private const ALLOWED = [
        'image/png' => IMAGETYPE_PNG,
        'image/jpeg' => IMAGETYPE_JPEG,
        'image/gif' => IMAGETYPE_GIF,
        'image/bmp' => IMAGETYPE_BMP,
        'image/x-ms-bmp' => IMAGETYPE_BMP,
    ];

    private function __construct()
    {
    }

    /**
     * @return string|null the MIME type to declare for the image (image/png...), or null when the
     *                     bytes are not an allowed image within MAX_DIMENSION_PX
     */
    public static function mimeType(string $bytes): ?string
    {
        $detected = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        if (!is_string($detected) || !isset(self::ALLOWED[$detected])) {
            return null;
        }

        // `@` because a truncated image makes getimagesizefromstring emit a warning, which Laravel
        // would turn into a 500 instead of a refusal.
        $size = @getimagesizefromstring($bytes);
        if ($size === false || $size[2] !== self::ALLOWED[$detected]) {
            return null;
        }
        if ($size[0] < 1 || $size[1] < 1 || $size[0] > self::MAX_DIMENSION_PX || $size[1] > self::MAX_DIMENSION_PX) {
            return null;
        }

        // The header can be valid while the pixel data is missing or corrupt: decode the whole image
        // once, within the dimensions checked above, so Dompdf never gets one it cannot draw.
        if (@imagecreatefromstring($bytes) === false) {
            return null;
        }

        return image_type_to_mime_type($size[2]);
    }
}
