<?php

namespace Tests\Feature;

use App\Helpers\PublicHost;
use App\Helpers\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakeHostResolver;
use Tests\Support\LocalServers;
use Tests\TestCase;

/**
 * A presigned S3 PUT stores the request body as the object: the body must be the PDF bytes
 * themselves, not a multipart envelope around them.
 */
class S3RawBodyTest extends TestCase
{
    use LocalServers;

    private const PDF_MAGIC = '%PDF-';
    private const PDF_TRAILER = "%%EOF\n";
    // Bytes above 0x7F and NUL: a body that goes through a text or UTF-8 conversion changes.
    private const BINARY_BLOCK_BYTES = 256;
    // Several MB, well above any buffer a client or the capture server may use by default.
    private const LARGE_PDF_BYTES = 6 * 1024 * 1024;

    private static string $captureFile;
    private static string $baseUrl;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        self::$captureFile = sys_get_temp_dir() . '/ias-s3-raw-test-' . getmypid() . '-requests.jsonl';
        self::$baseUrl = self::startHttpServer(self::$captureFile);
    }

    public static function tearDownAfterClass(): void
    {
        self::stopProcesses();
        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        parent::setUp();
        file_put_contents(self::$captureFile, '');
        $this->app->instance(PublicHost::class, new PublicHost(new FakeHostResolver(), ['127.0.0.1']));
    }

    /** A binary PDF-shaped document: header, every byte value, padding up to $size, trailer. */
    private static function pdf(int $size = 0): string
    {
        $head = self::PDF_MAGIC . "1.4\n%\xE2\xE3\xCF\xD3\n" . implode('', array_map('chr', range(0, self::BINARY_BLOCK_BYTES - 1)));
        $padding = str_repeat("0123456789abcdef\r\n", (int) max(0, ($size - strlen($head) - strlen(self::PDF_TRAILER)) / 18));

        return $head . $padding . self::PDF_TRAILER;
    }

    /** @return array[] */
    private function captured(): array
    {
        $lines = array_filter(explode("\n", file_get_contents(self::$captureFile)));

        return array_map(fn ($line) => json_decode($line, true), array_values($lines));
    }

    private function upload(string $pdf, string $path = '/bucket/key.pdf?X-Amz-Signature=secret'): array
    {
        return (new Storage($pdf))->uploadS3(self::$baseUrl . $path);
    }

    /** @return array the single captured request */
    private function theRequest(): array
    {
        $requests = $this->captured();
        $this->assertCount(1, $requests);

        return $requests[0];
    }

    public function testTheObjectIsExactlyThePdfBytes(): void
    {
        $pdf = self::pdf();

        $result = $this->upload($pdf);

        $this->assertTrue($result['uploaded']);
        $request = $this->theRequest();
        $this->assertSame('PUT', $request['method']);
        $body = base64_decode($request['body_base64'], true);
        $this->assertSame($pdf, $body);
        $this->assertStringStartsWith(self::PDF_MAGIC, $body);
        $this->assertMatchesRegularExpression('/%%EOF\n?$/', $body);
    }

    public function testTheRealExamplePdfIsSentUnchanged(): void
    {
        $pdf = file_get_contents(base_path('example.pdf'));
        $this->assertStringStartsWith(self::PDF_MAGIC, $pdf);

        $this->upload($pdf);

        $this->assertSame($pdf, base64_decode($this->theRequest()['body_base64'], true));
    }

    public function testTheContentTypeIsApplicationPdf(): void
    {
        $this->upload(self::pdf());

        $headers = array_change_key_case($this->theRequest()['headers']);
        $this->assertSame('application/pdf', $headers['content-type']);
    }

    public function testTheContentLengthIsTheByteLengthOfThePdf(): void
    {
        $pdf = self::pdf();

        $this->upload($pdf);

        $headers = array_change_key_case($this->theRequest()['headers']);
        $this->assertSame((string) strlen($pdf), $headers['content-length']);
    }

    public function testNoMultipartEnvelope(): void
    {
        $this->upload(self::pdf());

        $request = $this->theRequest();
        $headers = array_change_key_case($request['headers']);
        $this->assertStringNotContainsString('multipart', $headers['content-type']);
        $this->assertArrayNotHasKey('content-disposition', $headers);
        $body = base64_decode($request['body_base64'], true);
        $this->assertStringNotContainsString('Content-Disposition', $body);
        $this->assertStringNotContainsString('Content-Type:', $body);
        $this->assertSame([], $request['files']);
    }

    public function testALargePdfIsSentWhole(): void
    {
        $pdf = self::pdf(self::LARGE_PDF_BYTES);
        $this->assertGreaterThanOrEqual(self::LARGE_PDF_BYTES - 64, strlen($pdf));

        $result = $this->upload($pdf);

        $this->assertTrue($result['uploaded']);
        $request = $this->theRequest();
        $headers = array_change_key_case($request['headers']);
        $this->assertSame((string) strlen($pdf), $headers['content-length']);
        $this->assertTrue($pdf === base64_decode($request['body_base64'], true), 'the large body differs from the PDF');
    }

    public function testAnEmptyDocumentIsSentAsAnEmptyBody(): void
    {
        $this->upload('');

        $request = $this->theRequest();
        $this->assertSame('', base64_decode($request['body_base64'], true));
        $this->assertSame('application/pdf', array_change_key_case($request['headers'])['content-type']);
    }

    public function testTheResponseShapeIsUnchanged(): void
    {
        $result = $this->upload(self::pdf());

        $this->assertSame(['uploaded' => true, 'path' => self::$baseUrl . '/bucket/key.pdf'], $result);
    }

    #[DataProvider('remoteErrorStatusProvider')]
    public function testRemoteErrorsAreStillReported(int $status, string $phrase): void
    {
        $result = $this->upload(self::pdf(), "/status/{$status}");

        $this->assertSame(['uploaded', 'reason', 'message'], array_keys($result));
        $this->assertFalse($result['uploaded']);
        $this->assertSame($phrase, $result['reason']);
        $this->assertSame("HTTP/1.1 {$status} {$phrase}", $result['message'][0]);
    }

    public static function remoteErrorStatusProvider(): array
    {
        return [
            'bad request' => [400, 'Bad Request'],
            'forbidden' => [403, 'Forbidden'],
            'internal server error' => [500, 'Internal Server Error'],
        ];
    }

    public function testRedirectsAreStillNotFollowed(): void
    {
        $result = $this->upload(self::pdf(), '/redirect/307');

        $this->assertFalse($result['uploaded']);
        $this->assertSame('Temporary Redirect', $result['reason']);
        $this->assertCount(1, $this->captured());
    }

    public function testConnectionRefusedIsStillReportedGenerically(): void
    {
        $port = self::freePort();

        $result = (new Storage(self::pdf()))->uploadS3("http://127.0.0.1:{$port}/bucket/key.pdf");

        $this->assertSame([
            'uploaded' => false,
            'reason' => 'Connection failed',
            'message' => 'The S3 URL could not be reached.',
        ], $result);
    }

    public function testAHostThatIsNotPublicIsStillRefusedBeforeAnyRequest(): void
    {
        $this->app->instance(PublicHost::class, new PublicHost(new FakeHostResolver(), []));

        $result = $this->upload(self::pdf());

        $this->assertSame('Host not allowed', $result['reason']);
        $this->assertSame([], $this->captured());
    }
}
