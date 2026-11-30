<?php

namespace Tests\Unit;

use App\Helpers\FileName;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class FileNameTest extends TestCase
{
    private const FALLBACK = 'fallback';

    /** Names whose exact sanitized form is part of the contract. */
    public static function exactProvider(): array
    {
        return [
            'plain id' => ['INV-42', 'INV-42'],
            'dots and underscores are kept' => ['inv_2024.v2', 'inv_2024.v2'],
            'slashes' => ['INV/2024/001', 'INV_2024_001'],
            'ftp subdirectory id' => ['x/a/b/c', 'x_a_b_c'],
            'path traversal' => ['../../etc/passwd', 'etc_passwd'],
            'backslash' => ['a\\b', 'a_b'],
            'header injection quote' => ['x"; name="request', 'x_name_request'],
            'CR' => ["a\rb", 'a_b'],
            'LF' => ["a\nb", 'a_b'],
            'CRLF' => ["a\r\nb", 'a_b'],
            // Str::ascii drops NUL instead of mapping it to `_`.
            'NUL' => ["a\0b", 'ab'],
            'TAB' => ["a\tb", 'a_b'],
            'full injection payload' => ["x\"; name=\"request\r\nX-Injected: 1", 'x_name_request_X-Injected_1'],
            'accent' => ['Facture é', 'Facture_e'],
            'only a leading dot run' => ['...hidden', 'hidden'],
            'dot runs collapse' => ['a...b', 'a.b'],
            'leading dash' => ['-rf', 'rf'],
            'leading dashes' => ['--x', 'x'],
            'trailing dot' => ['abc.', 'abc'],
            'trailing dot and space' => ['abc. ', 'abc'],
            'surrounding spaces' => [' INV 1 ', 'INV_1'],
            'underscore runs collapse' => ['a___b', 'a_b'],
            'emoji dropped' => ['🧾 7', '7'],
            'RTL override dropped' => ["a\u{202E}fdp.exe", 'afdp.exe'],
            'length at the cap' => [str_repeat('a', FileName::MAX_LENGTH), str_repeat('a', FileName::MAX_LENGTH)],
            'length over the cap' => [str_repeat('a', FileName::MAX_LENGTH + 1), str_repeat('a', FileName::MAX_LENGTH)],
            'very long' => [str_repeat('a', 300), str_repeat('a', FileName::MAX_LENGTH)],
            'extension survives the cap' => [str_repeat('a', 300) . '.pdf', str_repeat('a', FileName::MAX_LENGTH - 4) . '.pdf'],
            'reserved CON' => ['CON', '_CON'],
            'reserved lowercase nul with extension' => ['nul.txt', '_nul.txt'],
            'reserved COM1' => ['com1', '_com1'],
            'reserved LPT9 with extension' => ['LPT9.pdf', '_LPT9.pdf'],
            'reserved name only as a prefix of a longer word' => ['CONSOLE', 'CONSOLE'],
            'COM0 is not reserved' => ['COM0', 'COM0'],
        ];
    }

    #[DataProvider('exactProvider')]
    public function testSanitizesToTheExpectedName(string $input, string $expected): void
    {
        $this->assertSame($expected, FileName::sanitize($input, self::FALLBACK));
    }

    /** Names that carry nothing usable: the fallback applies. */
    public static function fallbackProvider(): array
    {
        return [
            'empty' => [''],
            'spaces' => ['   '],
            'tabs and newlines' => ["\t\r\n"],
            'single dot' => ['.'],
            'double dot' => ['..'],
            'only dots' => ['.....'],
            'only dashes' => ['---'],
            'only underscores' => ['___'],
            'only slashes' => ['///'],
            'emoji only' => ['🧾'],
            'RTL override only' => ["\u{202E}"],
            'NUL only' => ["\0"],
        ];
    }

    #[DataProvider('fallbackProvider')]
    public function testUnusableNamesGetTheFallback(string $input): void
    {
        $this->assertSame(self::FALLBACK, FileName::sanitize($input, self::FALLBACK));
    }

    /** Every input, whatever it holds, must come out as a flat, printable, bounded name. */
    public static function invariantProvider(): array
    {
        $names = array_merge(
            array_column(self::exactProvider(), 0),
            array_column(self::fallbackProvider(), 0),
            [
                '請求書 2024',
                'Счёт №1',
                "evil\u{202E}gpj.exe",
                "zero\u{200B}width",
                'a/../b',
                '/etc/passwd',
                'C:\\Windows\\win.ini',
                str_repeat('é', 300),
                str_repeat('../', 100),
                str_repeat('.a', 200),
                "\x01\x02\x1f\x7f",
                'AUX',
                'prn.',
                'file.name.with.many.dots.pdf',
                '.htaccess',
                '-',
                '~',
            ],
        );

        return array_combine(
            array_map(fn ($n, $i) => $i . ': ' . substr(json_encode($n, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE), 0, 40), $names, array_keys($names)),
            array_map(fn ($n) => [$n], $names),
        );
    }

    #[DataProvider('invariantProvider')]
    public function testOutputIsAlwaysSafe(string $input): void
    {
        $out = FileName::sanitize($input, self::FALLBACK);

        $this->assertNotSame('', $out);
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9._-]+$/', $out);
        $this->assertStringNotContainsString('..', $out);
        $this->assertStringNotContainsString('/', $out);
        $this->assertStringNotContainsString('\\', $out);
        $this->assertStringNotContainsString('"', $out);
        $this->assertDoesNotMatchRegularExpression('/[\x00-\x1f\x7f]/', $out);
        $this->assertDoesNotMatchRegularExpression('/^[.\-]/', $out);
        $this->assertDoesNotMatchRegularExpression('/[. ]$/', $out);
        $this->assertLessThanOrEqual(FileName::MAX_LENGTH, strlen($out));
        $this->assertDoesNotMatchRegularExpression('/^(CON|PRN|AUX|NUL|COM[1-9]|LPT[1-9])(\.|$)/i', $out);
    }

    public function testSanitizingTwiceChangesNothing(): void
    {
        foreach (self::exactProvider() as [$input]) {
            $once = FileName::sanitize($input, self::FALLBACK);
            $this->assertSame($once, FileName::sanitize($once, self::FALLBACK), "input: " . json_encode($input));
        }
    }

    /** The longest invoice file name must stay under the 255-byte limit of common file systems. */
    public function testInvoiceFileNameFitsFileSystemLimit(): void
    {
        $name = 'invoice_' . FileName::sanitize(str_repeat('a', 255), 'x') . '_' . PHP_INT_MAX . '.pdf';

        $this->assertLessThan(255, strlen($name));
    }
}
