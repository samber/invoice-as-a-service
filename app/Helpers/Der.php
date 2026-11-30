<?php

namespace App\Helpers;

use RuntimeException;

/**
 * Just enough DER to splice an attribute into a CMS structure: split a value into
 * tag-length-value children and encode a new one. Not a general ASN.1 parser.
 */
final class Der
{
    /**
     * Splits the content of a constructed value into its children.
     *
     * @return array<int,array{tag:int,content:string,raw:string}> raw = the whole TLV, content = its value
     *
     * @throws RuntimeException on high-tag-number tags, indefinite lengths or truncated data
     */
    public static function children(string $content): array
    {
        $children = [];
        $pos = 0;
        $end = strlen($content);
        while ($pos < $end) {
            $tag = ord($content[$pos]);
            // Low tag numbers only: a 0x1F tag byte announces a multi-byte tag, which CMS never uses here.
            if (($tag & 0x1F) === 0x1F || $pos + 1 >= $end) {
                throw new RuntimeException('Malformed DER: unsupported or truncated tag.');
            }
            $first = ord($content[$pos + 1]);
            if ($first < 0x80) {
                $length = $first;
                $headerLength = 2;
            } else {
                $lengthBytes = $first & 0x7F;
                // 0x80 is the BER indefinite form, which DER forbids.
                if ($lengthBytes === 0 || $lengthBytes > 4 || $pos + 2 + $lengthBytes > $end) {
                    throw new RuntimeException('Malformed DER: unsupported or truncated length.');
                }
                $length = 0;
                for ($i = 0; $i < $lengthBytes; $i++) {
                    $length = ($length << 8) | ord($content[$pos + 2 + $i]);
                }
                $headerLength = 2 + $lengthBytes;
            }
            if ($pos + $headerLength + $length > $end) {
                throw new RuntimeException('Malformed DER: value runs past its container.');
            }
            $children[] = [
                'tag' => $tag,
                'content' => substr($content, $pos + $headerLength, $length),
                'raw' => substr($content, $pos, $headerLength + $length),
            ];
            $pos += $headerLength + $length;
        }

        return $children;
    }

    public static function encode(int $tag, string $content): string
    {
        return chr($tag) . self::length(strlen($content)) . $content;
    }

    private static function length(int $length): string
    {
        if ($length < 0x80) {
            return chr($length);
        }
        $bytes = ltrim(pack('N', $length), "\x00");

        return chr(0x80 | strlen($bytes)) . $bytes;
    }
}
