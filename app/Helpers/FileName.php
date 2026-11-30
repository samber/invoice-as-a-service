<?php

namespace App\Helpers;

use Illuminate\Support\Str;

/**
 * Turns caller-supplied text into a file name that is safe on every channel it reaches
 * (FTP path, multipart `filename` of webhooks and Zapier, email attachment name).
 */
class FileName
{
    /**
     * Longest sanitized name. The invoice name adds `invoice_` (8), `_` (1), a Unix timestamp
     * (10 digits today, 19 at most) and `.pdf` (4): 200 + 32 stays under the 255-byte limit of
     * common file systems.
     */
    public const MAX_LENGTH = 200;

    /** Device names Windows refuses as file names, with or without an extension. */
    private const RESERVED = '/^(CON|PRN|AUX|NUL|COM[1-9]|LPT[1-9])(\.|$)/i';

    /** Longest trailing `.ext` kept when the name is cut to MAX_LENGTH. */
    private const MAX_EXTENSION_LENGTH = 10;

    /**
     * Returns $name reduced to `[A-Za-z0-9._-]`: transliterated to ASCII, every other character
     * replaced by `_`, runs of `_` and `.` collapsed, never starting with `.`, `_` or `-`, never
     * ending with `.` or `_`, at most MAX_LENGTH characters, never a Windows device name.
     * $fallback is returned when nothing usable is left; it must itself be a safe name.
     */
    public static function sanitize(string $name, string $fallback): string
    {
        // Str::ascii drops what it cannot transliterate (emoji, bidirectional controls).
        $clean = Str::ascii($name);
        $clean = preg_replace('/[^A-Za-z0-9._-]/', '_', $clean);
        $clean = preg_replace(['/_{2,}/', '/\.{2,}/'], ['_', '.'], $clean);
        $clean = self::trim($clean);

        if ($clean === '') {
            return $fallback;
        }

        if (preg_match(self::RESERVED, $clean) === 1) {
            $clean = '_' . $clean;
        }

        return strlen($clean) > self::MAX_LENGTH ? self::truncate($clean) : $clean;
    }

    private static function trim(string $name): string
    {
        return rtrim(ltrim($name, '._-'), '._');
    }

    /** Cuts to MAX_LENGTH, keeping a short trailing extension such as `.pdf`. */
    private static function truncate(string $name): string
    {
        $extension = '';
        $dot = strrpos($name, '.');
        if ($dot !== false && strlen($name) - $dot <= self::MAX_EXTENSION_LENGTH + 1) {
            $extension = substr($name, $dot);
            $name = substr($name, 0, $dot);
        }

        return rtrim(substr($name, 0, self::MAX_LENGTH - strlen($extension)), '._') . $extension;
    }
}
