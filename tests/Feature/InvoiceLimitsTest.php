<?php

namespace Tests\Feature;

use App\Helpers\PDF;
use App\Helpers\Storage;
use Illuminate\Testing\TestResponse;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Size and range limits of the request body, and malformed input that must be a 422, never a 500.
 *
 * Most pivot tests send a deliberately invalid `lang` next to the field under test: the request
 * always stops at validation, so a missing limit shows up as a failed assertion instead of an
 * expensive render, an upload or an out-of-memory crash.
 */
class InvoiceLimitsTest extends TestCase
{
    private const ENDPOINT = '/api/invoice/generate';

    private const MAX_REQUEST_BYTES = 4 * 1024 * 1024;

    // Encoded length (data URI prefix included) accepted for company.logo_b64.
    private const MAX_LOGO_B64_CHARS = 2800000;

    private const LOGO_DATA_URI_PREFIX = 'data:image/png;base64,';

    protected function setUp(): void
    {
        parent::setUp();
        // The rate limiter counts in the default cache store, a shared file store otherwise
        // (config/cache.php reads CACHE_DRIVER, not the CACHE_STORE of phpunit.xml).
        config(['cache.default' => 'array']);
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

    private function itemsPayload(int $count): array
    {
        return $this->payloadWithItems(array_fill(0, $count, ['title' => 'abc', 'price' => 1, 'tax' => 0]));
    }

    private function payloadWithItems(array $items): array
    {
        $payload = $this->payload();
        $payload['items'] = $items;

        return $payload;
    }

    /**
     * Posts a body that PHP cannot json_encode (INF) by swapping `"placeholder"` for raw JSON.
     */
    private function postRaw(array $payload, array $rawValues): TestResponse
    {
        $json = json_encode($payload, JSON_THROW_ON_ERROR);
        foreach ($rawValues as $placeholder => $raw) {
            $json = str_replace('"' . $placeholder . '"', $raw, $json);
        }

        return $this->call('POST', self::ENDPOINT, [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ], $json);
    }

    /** Validation stops the request: `lang` is the only error unless the field under test adds one. */
    private function validate(array $payload): TestResponse
    {
        $payload['lang'] = 'fr';
        $response = $this->postJson(self::ENDPOINT, $payload);
        $response->assertStatus(422);
        $this->assertArrayHasKey('lang', $response->json());

        return $response;
    }

    /**
     * @param string|null $limitText when set, the key may carry other errors (a DNS lookup of a made-up
     *                               host) as long as none of them names the limit
     */
    private function assertWithinLimit(array $payload, string $key, ?string $limitText = null): void
    {
        $errors = $this->validate($payload)->json();

        if ($limitText === null) {
            $this->assertArrayNotHasKey($key, $errors, "$key was rejected: " . json_encode($errors[$key] ?? null));

            return;
        }
        $this->assertStringNotContainsString($limitText, implode(' ', $errors[$key] ?? []));
    }

    private function assertOverLimit(array $payload, string $key, string $limitText): void
    {
        $errors = $this->validate($payload)->json();

        $this->assertArrayHasKey($key, $errors);
        $this->assertStringContainsString($limitText, implode(' ', $errors[$key]));
    }

    // items

    public function testItemsAcceptsMaximumCount(): void
    {
        $this->assertWithinLimit($this->itemsPayload(500), 'items');
    }

    public function testItemsRejectsOneOverMaximumCount(): void
    {
        $this->assertOverLimit($this->itemsPayload(501), 'items', '500');
    }

    public function testGenerateRendersMaximumItemsWithinMemoryBudget(): void
    {
        // Own process, started with PHP's default 128M memory_limit: the render only fits because it
        // raises the limit to 256M first.
        $process = new Process([
            PHP_BINARY,
            '-d', 'memory_limit=128M',
            __DIR__ . '/../Support/render-max-items.php',
        ], null, ['APP_ENV' => 'testing', 'LOG_CHANNEL' => 'null']);
        $process->setTimeout(120);
        $process->run();

        $this->assertTrue($process->isSuccessful(), $process->getErrorOutput() . $process->getOutput());
        $result = json_decode($process->getOutput(), true);
        $this->assertSame(201, $result['status']);
        $this->assertTrue($result['pdf']);
        $this->assertLessThan(256 * 1024 * 1024, $result['peak']);
    }

    public static function numericBounds(): array
    {
        // [field, value, accepted, number named by the error message]
        return [
            'price at limit' => ['price', 1000000000, true, ''],
            'price over limit' => ['price', 1000000001, false, '1000000000'],
            'price negative' => ['price', -0.01, false, '0'],
            'quantity at limit' => ['quantity', 1000000000, true, ''],
            'quantity over limit' => ['quantity', 1000000001, false, '1000000000'],
            'quantity negative' => ['quantity', -1, false, '0'],
            'tax below zero' => ['tax', -0.01, false, '0'],
            'tax zero' => ['tax', 0, true, ''],
            'tax at limit' => ['tax', 100, true, ''],
            'tax over limit' => ['tax', 100.01, false, '100'],
        ];
    }

    #[DataProvider('numericBounds')]
    public function testItemNumericBounds(string $field, int|float $value, bool $accepted, string $limitText): void
    {
        $payload = $this->payload(['items' => [[$field => $value]]]);

        $accepted
            ? $this->assertWithinLimit($payload, "items.0.$field")
            : $this->assertOverLimit($payload, "items.0.$field", $limitText);
    }

    public static function overflowingFields(): array
    {
        return [
            'price' => ['price'],
            'quantity' => ['quantity'],
            'tax' => ['tax'],
        ];
    }

    #[DataProvider('overflowingFields')]
    public function testItemNumberThatOverflowsToInfinityIsRejected(string $field): void
    {
        $payload = $this->payload(['items' => [[$field => '__INF__']]]);

        $response = $this->postRaw($payload, ['__INF__' => '1e309']);

        $response->assertStatus(422);
        $this->assertArrayHasKey("items.0.$field", $response->json());
    }

    // Line amount guard

    public function testLineAmountAtLimitIsAccepted(): void
    {
        // 1e9 x 1e6 = 1e15 is exact in a double.
        $payload = $this->payload(['items' => [['price' => 1000000000, 'quantity' => 1000000, 'tax' => 0]]]);

        $this->postJson(self::ENDPOINT, $payload)->assertStatus(201);
    }

    public function testLineAmountOverLimitIsRejectedOnTheItemKey(): void
    {
        $payload = $this->payload(['items' => [['price' => 1000000000, 'quantity' => 1000001, 'tax' => 0]]]);

        $response = $this->postJson(self::ENDPOINT, $payload);

        $response->assertStatus(422);
        $this->assertArrayHasKey('items.0', $response->json());
    }

    public function testLineAmountOfTwoMaximumFieldsIsRejected(): void
    {
        $payload = $this->payload(['items' => [['price' => 1000000000, 'quantity' => 1000000000, 'tax' => 0]]]);

        $this->postJson(self::ENDPOINT, $payload)->assertStatus(422)->assertJsonStructure(['items.0']);
    }

    public function testLineAmountGuardNamesTheOffendingItem(): void
    {
        $payload = $this->payloadWithItems([
            ['title' => 'fine', 'price' => 10, 'quantity' => 1, 'tax' => 0],
            ['title' => 'huge', 'price' => 1000000000, 'quantity' => 1000000000, 'tax' => 0],
        ]);

        $errors = $this->postJson(self::ENDPOINT, $payload)->assertStatus(422)->json();

        $this->assertArrayHasKey('items.1', $errors);
        $this->assertArrayNotHasKey('items.0', $errors);
    }

    public function testLineAmountGuardUsesDefaultQuantityWhenMissing(): void
    {
        $payload = $this->payload(['items' => [['price' => 1000000000, 'tax' => 0]]]);
        unset($payload['items'][0]['quantity']);

        $this->postJson(self::ENDPOINT, $payload)->assertStatus(201);
    }

    // customer.other and company.other

    public static function parties(): array
    {
        return ['customer' => ['customer'], 'company' => ['company']];
    }

    #[DataProvider('parties')]
    public function testOtherAcceptsMaximumEntryCount(string $party): void
    {
        $this->assertWithinLimit($this->payload([$party => ['other' => array_fill(0, 50, 'x')]]), "$party.other");
    }

    #[DataProvider('parties')]
    public function testOtherRejectsOneOverMaximumEntryCount(string $party): void
    {
        $this->assertOverLimit($this->payload([$party => ['other' => array_fill(0, 51, 'x')]]), "$party.other", '50');
    }

    #[DataProvider('parties')]
    public function testOtherContentLengthPivot(string $party): void
    {
        $at = ['title' => 't', 'content' => str_repeat('c', 2000)];
        $over = ['title' => 't', 'content' => str_repeat('c', 2001)];

        $this->assertWithinLimit($this->payload([$party => ['other' => [$at]]]), "$party.other.0");
        $this->assertOverLimit($this->payload([$party => ['other' => [$over]]]), "$party.other.0", 'content');
    }

    #[DataProvider('parties')]
    public function testOtherTitleLengthPivot(string $party): void
    {
        $at = ['title' => str_repeat('t', 255), 'content' => 'c'];
        $over = ['title' => str_repeat('t', 256), 'content' => 'c'];

        $this->assertWithinLimit($this->payload([$party => ['other' => [$at]]]), "$party.other.0");
        $this->assertOverLimit($this->payload([$party => ['other' => [$over]]]), "$party.other.0", 'title');
    }

    #[DataProvider('parties')]
    public function testOtherPlainStringLengthPivot(string $party): void
    {
        $this->assertWithinLimit($this->payload([$party => ['other' => [str_repeat('s', 2000)]]]), "$party.other.0");
        $this->assertOverLimit($this->payload([$party => ['other' => [str_repeat('s', 2001)]]]), "$party.other.0", '2000');
    }

    #[DataProvider('parties')]
    public function testOtherAsStringIsRejectedInsteadOfCrashing(string $party): void
    {
        $this->assertOverLimit($this->payload([$party => ['other' => 'just a string']]), "$party.other", 'array');
    }

    #[DataProvider('parties')]
    public function testOtherContentAsArrayIsRejectedInsteadOfCrashing(string $party): void
    {
        $payload = $this->payload([$party => ['other' => [['title' => 'a', 'content' => ['x']]]]]);

        $response = $this->postJson(self::ENDPOINT, $payload);

        $response->assertStatus(422);
        $this->assertArrayHasKey("$party.other.0", $response->json());
    }

    #[DataProvider('parties')]
    public function testOtherTitleAsArrayIsRejectedInsteadOfCrashing(string $party): void
    {
        $payload = $this->payload([$party => ['other' => [['title' => ['x'], 'content' => 'c']]]]);

        $response = $this->postJson(self::ENDPOINT, $payload);

        $response->assertStatus(422);
        $this->assertArrayHasKey("$party.other.0", $response->json());
    }

    #[DataProvider('parties')]
    public function testOtherStillAcceptsPlainStringsAndTitleContentPairs(string $party): void
    {
        $payload = $this->payload([$party => ['other' => ['plain', ['title' => 'VAT', 'content' => 'FR123']]]]);

        $this->postJson(self::ENDPOINT, $payload)->assertStatus(201);
    }

    // company.logo*

    public static function logoUrlFields(): array
    {
        return ['logo' => ['logo'], 'logo_url' => ['logo_url']];
    }

    #[DataProvider('logoUrlFields')]
    public function testLogoUrlLengthPivot(string $field): void
    {
        $prefix = 'https://example.com/';
        $at = $prefix . str_repeat('a', 2048 - strlen($prefix));

        $this->assertWithinLimit($this->payload(['company' => [$field => $at]]), "company.$field");
        $this->assertOverLimit($this->payload(['company' => [$field => $at . 'a']]), "company.$field", '2048');
    }

    /** Minimal PNG whose pixel data is all zeros, deflated row by row: a huge canvas costs no memory. */
    private static function blankPng(int $width, int $height, int $colorType = 6, string $extraChunk = ''): string
    {
        $chunk = fn (string $type, string $data) => pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
        $bytesPerPixel = $colorType === 6 ? 4 : 3;
        $row = str_repeat("\0", 1 + $width * $bytesPerPixel);
        $deflate = deflate_init(ZLIB_ENCODING_DEFLATE);
        $pixels = '';
        for ($y = 0; $y < $height; $y++) {
            $pixels .= deflate_add($deflate, $row, ZLIB_NO_FLUSH);
        }
        $pixels .= deflate_add($deflate, '', ZLIB_FINISH);

        return "\x89PNG\r\n\x1a\n"
            . $chunk('IHDR', pack('NNCCCCC', $width, $height, 8, $colorType, 0, 0, 0))
            . $extraChunk
            . $chunk('IDAT', $pixels)
            . $chunk('IEND', '');
    }

    private static function logoDataUri(string $png): string
    {
        return self::LOGO_DATA_URI_PREFIX . base64_encode($png);
    }

    public static function logoDimensions(): array
    {
        return [
            '2000x2000 at limit' => [2000, 2000, true],
            '2001x2000 wide' => [2001, 2000, false],
            '2000x2001 tall' => [2000, 2001, false],
            '6000x6000 alpha bomb' => [6000, 6000, false],
            '1x1' => [1, 1, true],
        ];
    }

    #[DataProvider('logoDimensions')]
    public function testLogoDimensionsPivot(int $width, int $height, bool $accepted): void
    {
        $payload = $this->payload(['company' => ['logo_b64' => self::logoDataUri(self::blankPng($width, $height))]]);

        $accepted
            ? $this->assertWithinLimit($payload, 'company.logo_b64')
            : $this->assertOverLimit($payload, 'company.logo_b64', 'image');
    }

    public function testLogoAtMaximumDimensionsRenders(): void
    {
        $payload = $this->payload(['company' => ['logo_b64' => self::logoDataUri(self::blankPng(2000, 2000))]]);

        $this->postJson(self::ENDPOINT, $payload)->assertStatus(201);
    }

    public function testLogoWithInvalidBase64AlphabetIsRejected(): void
    {
        $valid = base64_encode(self::blankPng(1, 1));
        $payload = $this->payload(['company' => ['logo_b64' => self::LOGO_DATA_URI_PREFIX . '!!!' . $valid]]);

        $this->assertOverLimit($payload, 'company.logo_b64', 'image');
    }

    public function testLogoThatIsNotAStringIsRejected(): void
    {
        $this->assertOverLimit($this->payload(['company' => ['logo_b64' => ['data:image/png;base64,AAAA']]]), 'company.logo_b64', 'string');
    }

    /** PNG whose data URI is exactly $length characters: a tEXt chunk pads it, unpadded base64 trims the tail. */
    private function logoDataUriOfLength(int $length): string
    {
        $encodedLength = $length - strlen(self::LOGO_DATA_URI_PREFIX);
        $bytes = intdiv($encodedLength, 4) * 3 + [0 => 0, 2 => 1, 3 => 2][$encodedLength % 4];
        $base = self::blankPng(1, 1);
        $padding = $bytes - strlen($base) - 12;
        $text = pack('N', $padding) . 'tEXt' . str_repeat('a', $padding) . pack('N', crc32('tEXt' . str_repeat('a', $padding)));
        $uri = self::LOGO_DATA_URI_PREFIX . rtrim(base64_encode(self::blankPng(1, 1, 6, $text)), '=');
        $this->assertSame($length, strlen($uri));

        return $uri;
    }

    public function testLogoEncodedSizePivot(): void
    {
        $at = $this->payload(['company' => ['logo_b64' => $this->logoDataUriOfLength(self::MAX_LOGO_B64_CHARS)]]);
        $over = $this->payload(['company' => ['logo_b64' => $this->logoDataUriOfLength(self::MAX_LOGO_B64_CHARS + 1)]]);

        $this->assertWithinLimit($at, 'company.logo_b64');
        $this->assertOverLimit($over, 'company.logo_b64', (string) self::MAX_LOGO_B64_CHARS);
    }

    // Delivery fields

    public function testWebhookUrlLengthPivot(): void
    {
        $prefix = 'https://no-such-host.invalid/';
        $at = $prefix . str_repeat('a', 4096 - strlen($prefix));

        $this->assertWithinLimit($this->payload(['webhook' => ['url' => $at]]), 'webhook.url', '4096');
        $this->assertOverLimit($this->payload(['webhook' => ['url' => $at . 'a']]), 'webhook.url', '4096');
    }

    public function testS3PresignedUrlLengthPivot(): void
    {
        $prefix = 'https://no-such-host.invalid/';
        $at = $prefix . str_repeat('a', 4096 - strlen($prefix));

        $this->assertWithinLimit($this->payload(['s3' => ['presigned_url' => $at]]), 's3.presigned_url', '4096');
        $this->assertOverLimit($this->payload(['s3' => ['presigned_url' => $at . 'a']]), 's3.presigned_url', '4096');
    }

    public function testZapierUrlAndFilenameLengthPivot(): void
    {
        $prefix = 'https://hooks.zapier.com/hooks/catch/';
        $at = $prefix . str_repeat('a', 4096 - strlen($prefix));

        $this->assertWithinLimit($this->payload(['zapier' => ['zap_url' => $at]]), 'zapier.zap_url');
        $this->assertOverLimit($this->payload(['zapier' => ['zap_url' => $at . 'a']]), 'zapier.zap_url', '4096');

        $this->assertWithinLimit($this->payload(['zapier' => ['filename' => str_repeat('f', 255)]]), 'zapier.filename');
        $this->assertOverLimit($this->payload(['zapier' => ['filename' => str_repeat('f', 256)]]), 'zapier.filename', '255');
    }

    public function testWebhookHeaderCountPivot(): void
    {
        $headers = fn (int $count) => array_combine(
            array_map(fn ($i) => "x-h-$i", range(1, $count)),
            array_fill(0, $count, 'v'),
        );

        $this->assertWithinLimit($this->payload(['webhook' => ['headers' => $headers(20)]]), 'webhook.headers');
        $this->assertOverLimit($this->payload(['webhook' => ['headers' => $headers(21)]]), 'webhook.headers', '20');
    }

    public function testWebhookHeaderValueLengthPivot(): void
    {
        $this->assertWithinLimit($this->payload(['webhook' => ['headers' => ['x-token' => str_repeat('v', 4096)]]]), 'webhook.headers.x-token');
        $this->assertOverLimit($this->payload(['webhook' => ['headers' => ['x-token' => str_repeat('v', 4097)]]]), 'webhook.headers.x-token', '4096');
    }

    public function testWebhookHeaderValueMustBeAString(): void
    {
        $this->assertOverLimit($this->payload(['webhook' => ['headers' => ['x-token' => ['a']]]]), 'webhook.headers.x-token', 'string');
    }

    public function testWebhookHeadersAsStringIsRejectedInsteadOfCrashing(): void
    {
        $this->assertOverLimit($this->payload(['webhook' => ['headers' => 'x-token: abc']]), 'webhook.headers', 'array');
    }

    // decimals

    private function builtInvoiceTotal(array $override): string
    {
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
            $logged[] = $event->message;
        });

        $this->postJson(self::ENDPOINT, $this->payload($override))->assertStatus(201);

        $building = array_values(array_filter($logged, fn ($m) => str_contains($m, 'Building invoice')));
        $this->assertCount(1, $building);
        $this->assertSame(1, preg_match('/: (\S+) EUR /', $building[0], $m));

        return $m[1];
    }

    public function testDecimalsZeroIsKeptAndRoundsToWholeUnits(): void
    {
        $item = ['items' => [['price' => 10.5, 'quantity' => 1, 'tax' => 0]]];

        $this->assertSame('11', $this->builtInvoiceTotal($item + ['decimals' => 0]));
    }

    public function testDecimalsDefaultToTwoWhenAbsentOrNull(): void
    {
        $item = ['items' => [['price' => 10.005, 'quantity' => 1, 'tax' => 0]]];

        $this->assertSame('10.01', $this->builtInvoiceTotal($item));
        $this->assertSame('10.01', $this->builtInvoiceTotal($item + ['decimals' => null]));
    }

    public function testDecimalsZeroRendersWholeAmountsInTheTemplate(): void
    {
        $pdf = new PDF(
            'INV-1', 'EUR', 'en', '01 Jan 2024', '01 Feb 2024', false, null, null, null,
            [['title' => 'Consulting', 'price' => 11, 'quantity' => 1, 'tax' => 0, 'total' => 11.0]],
            ['summary' => 'Customer Inc', 'address_line_1' => '1 Customer street'],
            ['summary' => 'Company Inc', 'address_line_1' => '1 Company street'],
            11.0, 0.0, 11.0, 0
        );

        $html = view('invoices.default', ['data' => $pdf])->render();

        $this->assertStringContainsString('11 EUR', $html);
        $this->assertStringNotContainsString('11.00', $html);
    }

    // Request level

    private function bodyOfSize(int $bytes): string
    {
        $json = json_encode(array_replace($this->payload(), ['lang' => 'fr']));
        $this->assertLessThanOrEqual($bytes, strlen($json));

        // Trailing whitespace keeps the JSON valid.
        return $json . str_repeat(' ', $bytes - strlen($json));
    }

    private function postBody(string $body): TestResponse
    {
        return $this->call('POST', self::ENDPOINT, [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'CONTENT_LENGTH' => strlen($body),
            'HTTP_ACCEPT' => 'application/json',
        ], $body);
    }

    public function testBodyAtSizeLimitReachesValidation(): void
    {
        $response = $this->postBody($this->bodyOfSize(self::MAX_REQUEST_BYTES));

        $response->assertStatus(422);
        $this->assertArrayHasKey('lang', $response->json());
    }

    public function testBodyOneByteOverSizeLimitIsRejectedWith413(): void
    {
        $response = $this->postBody($this->bodyOfSize(self::MAX_REQUEST_BYTES + 1));

        $response->assertStatus(413);
        $this->assertStringContainsString('application/json', $response->headers->get('Content-Type'));
        $this->assertIsString($response->json('message'));
    }

    public function testEmptyBodyIsNotAffectedBySizeLimit(): void
    {
        $this->postJson(self::ENDPOINT, [])->assertStatus(422);
    }

    public function testRateLimitIs120RequestsPerMinute(): void
    {
        $response = $this->postJson(self::ENDPOINT, []);

        $this->assertSame('120', $response->headers->get('X-RateLimit-Limit'));
    }

    // Timeouts and resource guard

    public function testFtpTimeoutIsOneMinute(): void
    {
        $this->assertSame(60, Storage::FTP_TIMEOUT_SECONDS);
    }

    public function testRemoteFetchTimeoutIsTenSeconds(): void
    {
        $this->assertSame(10, PDF::REMOTE_FETCH_TIMEOUT_SECONDS);
    }

    public static function memoryLimits(): array
    {
        return [
            '64M is raised' => ['64M', '256M'],
            '128M is raised' => ['128M', '256M'],
            '255M is raised' => ['255M', '256M'],
            '262143K is raised' => ['262143K', '256M'],
            '256M is kept' => ['256M', null],
            '257M is kept' => ['257M', null],
            '512M is kept' => ['512M', null],
            '1G is kept' => ['1G', null],
            'unlimited is kept' => ['-1', null],
        ];
    }

    #[DataProvider('memoryLimits')]
    public function testRaisedMemoryLimit(string $current, ?string $expected): void
    {
        $this->assertSame($expected, PDF::raisedMemoryLimit($current));
    }

    public function testRenderLimitsSetExecutionTimeAndKeepMemoryAtLeast256M(): void
    {
        $time = ini_get('max_execution_time');

        try {
            PDF::raiseRenderLimits();

            $this->assertSame('180', ini_get('max_execution_time'));
            $limit = ini_get('memory_limit');
            $this->assertTrue($limit === '-1' || $this->bytes($limit) >= 256 * 1024 * 1024, "memory_limit is $limit");
        } finally {
            set_time_limit((int) $time);
        }
    }

    private function bytes(string $shorthand): int
    {
        $unit = strtoupper(substr($shorthand, -1));

        return (int) $shorthand * match ($unit) {
            'G' => 1024 ** 3,
            'M' => 1024 ** 2,
            'K' => 1024,
            default => 1,
        };
    }
}
