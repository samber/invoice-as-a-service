<?php

namespace Tests\Feature;

use App\Helpers\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\LocalServers;
use Tests\TestCase;

/**
 * Zapier delivery: a 3xx answer is a failed delivery. The redirect is not followed and its
 * Location header, body and headers never reach the API caller.
 */
class ZapierRedirectTest extends TestCase
{
    use LocalServers;

    private const PDF = "%PDF-1.4 fake document\n";
    private const BODY_MARKER = 'SECRET-BODY-MARKER';
    private const HEADER_MARKER = 'HEADER-MARKER';
    private const REDIRECT_TARGET = '/redirect-target';

    private static string $captureFile;
    private static string $baseUrl;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        self::$captureFile = sys_get_temp_dir() . '/ias-zapier-redirect-test-' . getmypid() . '-requests.jsonl';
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
    }

    private function captured(): array
    {
        $lines = array_filter(explode("\n", file_get_contents(self::$captureFile)));

        return array_map(fn ($line) => json_decode($line, true), array_values($lines));
    }

    private function capturedPaths(): array
    {
        return array_column($this->captured(), 'path');
    }

    private function upload(string $path): array
    {
        return (new Storage(self::PDF))->uploadZapier(['zap_url' => self::$baseUrl . $path], 'invoice.pdf', ['id' => 'INV-1']);
    }

    // --- the redirect is not followed ----------------------------------------

    #[DataProvider('redirectStatusProvider')]
    public function testRedirectIsNotFollowedAndIsAFailedDelivery(int $status, string $phrase): void
    {
        $result = $this->upload("/redirect/{$status}");

        $this->assertSame(['uploaded' => false, 'reason' => $phrase, 'message' => "HTTP {$status} {$phrase}"], $result);
        // Only the hook itself was called: the redirect target saw nothing.
        $this->assertSame(["/redirect/{$status}"], $this->capturedPaths());
    }

    public static function redirectStatusProvider(): array
    {
        return [
            'moved permanently' => [301, 'Moved Permanently'],
            'found' => [302, 'Found'],
            'see other' => [303, 'See Other'],
            'temporary redirect' => [307, 'Temporary Redirect'],
            'permanent redirect' => [308, 'Permanent Redirect'],
        ];
    }

    public function testRedirectTargetReceivesARequestWhenCalledDirectly(): void
    {
        // Positive control: the target is reachable, so "zero requests" above means "not followed".
        $result = $this->upload(self::REDIRECT_TARGET);

        $this->assertTrue($result['uploaded']);
        $this->assertSame([self::REDIRECT_TARGET], $this->capturedPaths());
    }

    public function testRedirectLoopIsAFailedDeliveryAfterASingleRequest(): void
    {
        $result = $this->upload('/redirect-loop');

        $this->assertFalse($result['uploaded']);
        $this->assertSame('Found', $result['reason']);
        $this->assertSame('HTTP 302 Found', $result['message']);
        $this->assertSame(['/redirect-loop'], $this->capturedPaths());
    }

    public function testRedirectWithoutLocationIsAFailedDelivery(): void
    {
        $result = $this->upload('/redirect-no-location');

        $this->assertSame(['uploaded' => false, 'reason' => 'Found', 'message' => 'HTTP 302 Found'], $result);
    }

    public function testRedirectToAnErrorIsReportedAsTheRedirect(): void
    {
        $result = $this->upload('/redirect-to-leak');

        $this->assertSame('Found', $result['reason']);
        $this->assertSame(['/redirect-to-leak'], $this->capturedPaths());
    }

    // --- nothing from the redirect reaches the caller ------------------------
    //
    // InvoiceController puts the result of uploadZapier into the API response as is, and the Zapier
    // URL prefix rule applies to the instance configuration too (so no local stand-in can be reached
    // through the endpoint): the result is what the caller sees.

    #[DataProvider('redirectStatusProvider')]
    public function testResultHoldsNeitherLocationNorBodyNorHeaders(int $status, string $phrase): void
    {
        $content = json_encode($this->upload("/redirect/{$status}"));

        $this->assertStringNotContainsString('redirect-target', $content);
        $this->assertStringNotContainsString(self::BODY_MARKER, $content);
        $this->assertStringNotContainsStringIgnoringCase('location', $content);
        $this->assertStringNotContainsString('HTTP/1.1', $content);
    }

    public function testResultOfARedirectLoopHoldsNoRemoteText(): void
    {
        $content = json_encode($this->upload('/redirect-loop'));

        $this->assertStringNotContainsString('redirect-loop', $content);
        $this->assertStringNotContainsString(self::HEADER_MARKER, $content);
        $this->assertStringNotContainsString(self::$baseUrl, $content);
    }

    // --- everything else is unchanged ----------------------------------------

    public function testSuccessStillSucceeds(): void
    {
        $result = $this->upload('/status/200');

        $this->assertSame(['uploaded' => true, 'path' => self::$baseUrl . '/status/200', 'method' => 'POST'], $result);
    }

    #[DataProvider('errorStatusProvider')]
    public function testClientAndServerErrorsKeepTheirResult(int $status, string $phrase): void
    {
        $result = $this->upload("/status/{$status}");

        $this->assertSame(['uploaded', 'reason', 'message'], array_keys($result));
        $this->assertFalse($result['uploaded']);
        $this->assertSame($phrase, $result['reason']);
        $this->assertSame("HTTP/1.1 {$status} {$phrase}", $result['message'][0]);
    }

    public static function errorStatusProvider(): array
    {
        return [
            'bad request' => [400, 'Bad Request'],
            'not found' => [404, 'Not Found'],
            'internal server error' => [500, 'Internal Server Error'],
            'bad gateway' => [502, 'Bad Gateway'],
        ];
    }

    public function testConnectionRefusedKeepsItsResult(): void
    {
        $result = (new Storage(self::PDF))->uploadZapier(['zap_url' => 'http://127.0.0.1:1/zap'], 'invoice.pdf', ['id' => 'INV-1']);

        $this->assertSame(['uploaded' => false, 'reason' => null, 'message' => null], $result);
    }
}
