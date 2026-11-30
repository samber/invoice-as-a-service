<?php

namespace Tests\Feature;

use App\Helpers\PublicHost;
use App\Helpers\Storage;
use Illuminate\Validation\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakeHostResolver;
use Tests\Support\LocalServers;
use Tests\TestCase;

/**
 * S3 destinations: the presigned URL must resolve to public addresses (checked at validation
 * and again at delivery, where the connection is pinned to the checked addresses), redirects
 * are not followed, and transfer errors are reported without internal details.
 *
 * The capture server listens on 127.0.0.1, which the guard refuses: tests that need to reach it
 * swap in a PublicHost that trusts that one address.
 */
class S3HardeningTest extends TestCase
{
    use LocalServers;

    private const PDF = "%PDF-1.4 fake document\n";
    private const LOOPBACK = '127.0.0.1';

    private static string $captureFile;
    private static string $baseUrl;
    private static int $port;

    private FakeHostResolver $resolver;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        self::$captureFile = sys_get_temp_dir() . '/ias-s3-test-' . getmypid() . '-requests.jsonl';
        self::$baseUrl = self::startHttpServer(self::$captureFile);
        self::$port = (int) parse_url(self::$baseUrl, PHP_URL_PORT);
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
        // `active_url` does its own real DNS lookup: fake it so the guard decides.
        Validator::fakeDnsLookups();
    }

    protected function tearDown(): void
    {
        Validator::fakeDnsLookups(false);
        parent::tearDown();
    }

    private function guard(array $answers, array $trusted = []): void
    {
        $this->resolver = new FakeHostResolver($answers);
        $this->app->instance(PublicHost::class, new PublicHost($this->resolver, $trusted));
    }

    private function captured(): array
    {
        $lines = array_filter(explode("\n", file_get_contents(self::$captureFile)));

        return array_map(fn ($line) => json_decode($line, true), array_values($lines));
    }

    private function payload(array $override = []): array
    {
        return array_replace_recursive([
            'id' => 'INV-42',
            'currency' => 'EUR',
            'lang' => 'en',
            'date' => 1700000000,
            'due_date' => 1702592000,
            'items' => [['title' => 'Consulting', 'price' => 100, 'quantity' => 2, 'tax' => 20]],
            'customer' => ['summary' => 'Customer Inc', 'address_line_1' => '1 Customer street'],
            'company' => ['summary' => 'Company Inc', 'address_line_1' => '1 Company street'],
        ], $override);
    }

    private function assertNamesNoTarget(string $text): void
    {
        foreach (['127.0.0.1', 'localhost', 'bucket.test', 'internal.test', ':' . self::$port, ':1/', 'cURL', 'X-Amz'] as $needle) {
            $this->assertStringNotContainsStringIgnoringCase($needle, $text);
        }
    }

    // --- validation -------------------------------------------------------------

    #[DataProvider('refusedBodyUrlProvider')]
    public function testBodyUrlResolvingToANonPublicAddressIsRejected(string $url, array $answers): void
    {
        $this->guard($answers);

        $this->postJson('/api/invoice/generate', $this->payload(['s3' => ['presigned_url' => $url]]))
            ->assertStatus(422)
            ->assertJsonStructure(['s3.presigned_url']);

        $this->assertSame([], $this->captured());
    }

    public static function refusedBodyUrlProvider(): array
    {
        return [
            'private v4' => ['https://internal.test/key.pdf', ['internal.test' => ['10.0.0.1']]],
            'loopback v6' => ['https://internal.test/key.pdf', ['internal.test' => ['::1']]],
            'cloud metadata' => ['http://internal.test/latest/meta-data/', ['internal.test' => ['169.254.169.254']]],
            'CGNAT' => ['https://internal.test/key.pdf', ['internal.test' => ['100.64.0.1']]],
            'mapped private' => ['https://internal.test/key.pdf', ['internal.test' => ['::ffff:192.168.0.1']]],
            'one private answer among public ones' => ['https://internal.test/key.pdf', ['internal.test' => ['52.95.110.1', '10.0.0.1']]],
            'unresolvable' => ['https://internal.test/key.pdf', []],
            'localhost' => ['https://localhost/key.pdf', ['localhost' => ['52.95.110.1']]],
            'userinfo naming a public host' => ['https://bucket.test@internal.test/key.pdf', ['bucket.test' => ['52.95.110.1'], 'internal.test' => ['10.0.0.1']]],
            'upper case host' => ['https://INTERNAL.TEST/key.pdf', ['internal.test' => ['10.0.0.1']]],
        ];
    }

    public function testBodyUrlResolvingToATrustedAddressPassesValidation(): void
    {
        // Positive control for the rejections above: same request, an address the guard accepts.
        $this->guard(['bucket.test' => [self::LOOPBACK]], [self::LOOPBACK]);

        $this->postJson('/api/invoice/generate', $this->payload(['s3' => ['presigned_url' => 'http://bucket.test:' . self::$port . '/bucket/key.pdf']]))
            ->assertStatus(201)
            ->assertJsonPath('s3.uploaded', true);

        $this->assertSame('/bucket/key.pdf', $this->captured()[0]['path']);
    }

    // --- delivery: address check and pinning ------------------------------------

    public function testDeliveryRefusesANonPublicAddressAndSendsNothing(): void
    {
        $this->guard([]);

        $result = (new Storage(self::PDF))->uploadS3(self::$baseUrl . '/bucket/key.pdf');

        $this->assertSame(['uploaded' => false, 'reason' => 'Host not allowed', 'message' => 'The S3 URL is not allowed.'], $result);
        $this->assertSame([], $this->captured());
    }

    public function testDeliveryRechecksTheHostAfterValidation(): void
    {
        // The first lookup (validation) answers a trusted address, the second (delivery) a private one.
        $this->guard(['bucket.test' => [[self::LOOPBACK], ['10.0.0.1']]], [self::LOOPBACK]);

        $response = $this->postJson('/api/invoice/generate', $this->payload(['s3' => ['presigned_url' => 'http://bucket.test:' . self::$port . '/bucket/key.pdf']]));

        $response->assertStatus(502)
            ->assertJsonPath('s3.uploaded', false)
            ->assertJsonPath('s3.reason', 'Host not allowed')
            ->assertJsonPath('s3.message', 'The S3 URL is not allowed.');
        $this->assertSame(['bucket.test', 'bucket.test'], $this->resolver->lookups);
        $this->assertSame([], $this->captured());
    }

    public function testDeliveryConnectsToTheCheckedAddress(): void
    {
        // `.invalid` never resolves in real DNS: the upload only arrives through the pinned address.
        $this->guard(['pinned-bucket.invalid' => [self::LOOPBACK]], [self::LOOPBACK]);
        $url = 'http://pinned-bucket.invalid:' . self::$port . '/bucket/key.pdf?X-Amz-Signature=secret';

        $result = (new Storage(self::PDF))->uploadS3($url);

        $this->assertSame(['uploaded' => true, 'path' => 'http://pinned-bucket.invalid:' . self::$port . '/bucket/key.pdf'], $result);
        $requests = $this->captured();
        $this->assertCount(1, $requests);
        $this->assertSame('PUT', $requests[0]['method']);
        // The original host name is kept for the Host header (and TLS SNI).
        $this->assertSame('pinned-bucket.invalid:' . self::$port, array_change_key_case($requests[0]['headers'])['host']);
        $this->assertSame(['pinned-bucket.invalid'], $this->resolver->lookups);
    }

    // --- delivery: redirects ------------------------------------------------------

    #[DataProvider('redirectStatusProvider')]
    public function testRedirectIsAFailureAndIsNotFollowed(int $status, string $phrase): void
    {
        $this->guard([], [self::LOOPBACK]);

        $result = (new Storage(self::PDF))->uploadS3(self::$baseUrl . "/redirect/{$status}");

        $this->assertSame(['uploaded' => false, 'reason' => $phrase, 'message' => "HTTP {$status} {$phrase}"], $result);
        $this->assertStringNotContainsString('redirect-target', json_encode($result));
        $this->assertStringNotContainsString('SECRET-BODY-MARKER', json_encode($result));
        // Positive control: the first request was captured; the redirect target received nothing.
        $this->assertSame(["/redirect/{$status}"], array_column($this->captured(), 'path'));
    }

    public static function redirectStatusProvider(): array
    {
        return [
            'moved permanently' => [301, 'Moved Permanently'],
            'found' => [302, 'Found'],
            'temporary redirect' => [307, 'Temporary Redirect'],
            'permanent redirect' => [308, 'Permanent Redirect'],
        ];
    }

    // --- delivery: transfer errors ------------------------------------------------

    public function testConnectionRefusedIsReportedThroughTheApiWithoutDetails(): void
    {
        // Port 1 is closed: the connection is refused immediately.
        $this->guard(['bucket.test' => [self::LOOPBACK]], [self::LOOPBACK]);

        $response = $this->postJson('/api/invoice/generate', $this->payload(['s3' => ['presigned_url' => 'http://bucket.test:1/key.pdf?X-Amz-Signature=secret']]));

        $response->assertStatus(502)
            ->assertJsonPath('s3.uploaded', false)
            ->assertJsonPath('s3.reason', 'Connection failed')
            ->assertJsonPath('s3.message', 'The S3 URL could not be reached.');
        $this->assertNamesNoTarget($response->getContent());
    }

    public function testConnectionFailureKeepsTheResponseFieldNames(): void
    {
        $this->guard([], [self::LOOPBACK]);

        $result = (new Storage(self::PDF))->uploadS3('http://127.0.0.1:1/key.pdf');

        $this->assertSame(['uploaded' => false, 'reason' => 'Connection failed', 'message' => 'The S3 URL could not be reached.'], $result);
    }

    public function testTimeoutIsReportedWithoutDetails(): void
    {
        $this->guard([], [self::LOOPBACK]);
        config(['services.s3.timeout' => 1]);

        $result = (new Storage(self::PDF))->uploadS3(self::$baseUrl . '/sleep/2');

        $this->assertSame(['uploaded' => false, 'reason' => 'Connection failed', 'message' => 'The S3 URL could not be reached.'], $result);
    }

    public function testRemoteErrorStatusIsStillReported(): void
    {
        $this->guard([], [self::LOOPBACK]);

        $result = (new Storage(self::PDF))->uploadS3(self::$baseUrl . '/status/403');

        $this->assertFalse($result['uploaded']);
        $this->assertSame('Forbidden', $result['reason']);
    }
}
