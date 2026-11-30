<?php

namespace Tests\Feature;

use App\Helpers\PublicHost;
use App\Http\Controllers\InvoiceController;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakeHostResolver;
use Tests\Support\LocalServers;
use Tests\TestCase;

/**
 * Status of the generate response when delivery channels are requested: 201 when every channel
 * that ran succeeded, 502 (same JSON body) as soon as one failed, 201 with the PDF when no
 * channel was requested.
 */
class DeliveryStatusTest extends TestCase
{
    use LocalServers;

    private const LOOPBACK = '127.0.0.1';

    private static string $ftpDir;
    private static int $ftpPort;
    private static string $captureFile;
    private static string $baseUrl;
    private static int $httpPort;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        self::$ftpDir = sys_get_temp_dir() . '/ias-status-test-' . getmypid();
        mkdir(self::$ftpDir, 0777, true);
        self::$ftpPort = self::startFtpServer(self::$ftpDir);

        self::$captureFile = sys_get_temp_dir() . '/ias-status-test-' . getmypid() . '-requests.jsonl';
        self::$baseUrl = self::startHttpServer(self::$captureFile);
        self::$httpPort = (int) parse_url(self::$baseUrl, PHP_URL_PORT);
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
        foreach (glob(self::$ftpDir . '/*') as $file) {
            unlink($file);
        }
        // `active_url` does its own real DNS lookup: fake it so no test depends on the network.
        Validator::fakeDnsLookups();
    }

    protected function tearDown(): void
    {
        Validator::fakeDnsLookups(false);
        putenv('HTTPS_PROXY');
        parent::tearDown();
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
            'company' => ['summary' => 'Company Inc', 'address_line_1' => '1 Company street', 'email' => 'billing@company.test'],
        ], $override);
    }

    private function generate(array $override = [])
    {
        return $this->postJson('/api/invoice/generate', $this->payload($override));
    }

    // --- one channel at a time --------------------------------------------------

    private function ftp(string $password = 'pass'): array
    {
        return ['ftp' => [
            'host' => self::LOOPBACK,
            'port' => self::$ftpPort,
            'username' => 'user',
            'password' => $password,
            'path' => self::$ftpDir,
        ]];
    }

    private function s3(string $path): array
    {
        $this->app->instance(PublicHost::class, new PublicHost(new FakeHostResolver(['bucket.test' => [self::LOOPBACK]]), [self::LOOPBACK]));

        return ['s3' => ['presigned_url' => 'http://bucket.test:' . self::$httpPort . $path]];
    }

    private function envWebhook(string $path): void
    {
        config(['delivery.webhook' => ['url' => str_replace('127.0.0.1', 'localhost', self::$baseUrl) . $path, 'headers' => null]]);
    }

    public function testFtpSuccessIs201(): void
    {
        $this->generate($this->ftp())->assertStatus(201)->assertJsonPath('ftp.uploaded', true);
    }

    public function testFtpFailureIs502WithTheSameBodyShape(): void
    {
        $response = $this->generate($this->ftp('wrong'));

        $response->assertStatus(502)->assertJsonPath('ftp.uploaded', false)->assertJsonStructure(['ftp' => ['uploaded', 'message', 'path']]);
        $this->assertSame(['ftp'], array_keys($response->json()));
        $this->assertStringContainsString('application/json', $response->headers->get('Content-Type'));
    }

    public function testS3SuccessIs201(): void
    {
        $this->generate($this->s3('/bucket/key.pdf'))->assertStatus(201)->assertJsonPath('s3.uploaded', true);
    }

    public function testS3FailureIs502WithTheSameBodyShape(): void
    {
        $response = $this->generate($this->s3('/status/500'));

        $response->assertStatus(502)->assertJsonPath('s3.uploaded', false)->assertJsonStructure(['s3' => ['uploaded', 'reason', 'message']]);
        $this->assertSame(['s3'], array_keys($response->json()));
        $this->assertStringContainsString('application/json', $response->headers->get('Content-Type'));
    }

    public function testWebhookSuccessIs201(): void
    {
        $this->envWebhook('/hook');

        $this->generate()->assertStatus(201)->assertJsonPath('webhook.uploaded', true);
    }

    public function testWebhookFailureIs502WithTheSameBodyShape(): void
    {
        // Port 1 is closed: the connection is refused.
        $response = $this->generate(['webhook' => ['url' => 'https://localhost:1/hook']]);

        $response->assertStatus(502)->assertJsonPath('webhook.uploaded', false)->assertJsonStructure(['webhook' => ['uploaded', 'reason', 'message']]);
        $this->assertSame(['webhook'], array_keys($response->json()));
    }

    public function testZapierFailureIs502WithTheSameBodyShape(): void
    {
        // The Zapier host is fixed to https://hooks.zapier.com: a closed proxy port makes the request
        // fail locally, without any network access.
        putenv('HTTPS_PROXY=http://127.0.0.1:1');

        $response = $this->generate(['zapier' => ['zap_url' => 'https://hooks.zapier.com/hooks/catch/1/abc/']]);

        $response->assertStatus(502)->assertJsonPath('zapier.uploaded', false)->assertJsonStructure(['zapier' => ['uploaded', 'reason', 'message']]);
        $this->assertSame(['zapier'], array_keys($response->json()));
    }

    public function testEmailSuccessIs201(): void
    {
        Mail::fake();

        $this->generate(['email' => ['to' => 'john@customer.test']])->assertStatus(201)->assertJsonPath('email.sent', true);
    }

    public function testEmailFailureIs502WithTheSameBodyShape(): void
    {
        Mail::shouldReceive('send')->once()->andThrow(new \RuntimeException('Connection refused'));

        $response = $this->generate(['email' => ['to' => 'john@customer.test']]);

        $response->assertStatus(502)->assertJsonPath('email.sent', false)->assertJsonStructure(['email' => ['sent', 'message', 'recipients']]);
        $this->assertSame(['email'], array_keys($response->json()));
    }

    // --- several channels -------------------------------------------------------

    public function testPartialSuccessIs502AndReportsEveryChannel(): void
    {
        $response = $this->generate($this->ftp() + $this->s3('/status/500'));

        $response->assertStatus(502)
            ->assertJsonPath('ftp.uploaded', true)
            ->assertJsonPath('s3.uploaded', false);
        // The succeeded channel did deliver: a retry of the whole request sends the file there again.
        $this->assertCount(1, glob(self::$ftpDir . '/invoice_INV-42_*.pdf'));
    }

    public function testFailureInTheLastChannelStillWins(): void
    {
        // Email runs after every storage channel.
        Mail::shouldReceive('send')->once()->andThrow(new \RuntimeException('Connection refused'));

        $this->generate($this->ftp() + ['email' => ['to' => 'john@customer.test']])
            ->assertStatus(502)
            ->assertJsonPath('ftp.uploaded', true)
            ->assertJsonPath('email.sent', false);
    }

    public function testEveryChannelFailingIs502(): void
    {
        Mail::shouldReceive('send')->once()->andThrow(new \RuntimeException('Connection refused'));

        $this->generate($this->ftp('wrong') + $this->s3('/status/500') + ['email' => ['to' => 'john@customer.test']])
            ->assertStatus(502)
            ->assertJsonPath('ftp.uploaded', false)
            ->assertJsonPath('s3.uploaded', false)
            ->assertJsonPath('email.sent', false);
    }

    public function testEveryChannelSucceedingIs201(): void
    {
        Mail::fake();

        $this->generate($this->ftp() + $this->s3('/bucket/key.pdf') + ['email' => ['to' => 'john@customer.test']])
            ->assertStatus(201)
            ->assertJsonPath('ftp.uploaded', true)
            ->assertJsonPath('s3.uploaded', true)
            ->assertJsonPath('email.sent', true);
    }

    // --- no channel / env channel / per-request switch ------------------------------

    public function testNoChannelReturnsThePdfWith201(): void
    {
        $response = $this->generate();

        $response->assertStatus(201)->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $response->getContent());
    }

    public function testEnvConfiguredChannelFailingIs502(): void
    {
        $this->envWebhook('/status/500');

        $this->generate()->assertStatus(502)->assertJsonPath('webhook.uploaded', false);
    }

    public function testEnvConfiguredChannelSucceedingIs201(): void
    {
        config(['delivery.ftp' => [
            'host' => self::LOOPBACK, 'port' => (string) self::$ftpPort, 'ssl' => 'false', 'passive' => 'true',
            'username' => 'user', 'password' => 'pass', 'path' => self::$ftpDir,
        ]]);

        $this->generate()->assertStatus(201)->assertJsonPath('ftp.uploaded', true);
    }

    public function testDisabledPerRequestModeKeepsValidationErrorsAt422(): void
    {
        config(['delivery.per_request_enabled' => false]);

        $this->generate($this->ftp())->assertStatus(422)->assertJsonStructure(['delivery']);
        $this->assertSame([], glob(self::$ftpDir . '/*'));
    }

    public function testDisabledPerRequestModeStillReports502ForAFailingEnvChannel(): void
    {
        config(['delivery.per_request_enabled' => false]);
        $this->envWebhook('/status/500');

        $this->generate()->assertStatus(502)->assertJsonPath('webhook.uploaded', false);
    }

    public function testInvalidBodyIsStill422(): void
    {
        $this->generate($this->ftp() + ['id' => ''])->assertStatus(422);
    }

    // --- the decision itself, on result shapes no channel produces today ----------

    /** @param array<string, mixed> $response */
    #[DataProvider('resultShapeProvider')]
    public function testDeliveryFailedDecision(array $response, bool $expected): void
    {
        $method = new \ReflectionMethod(InvoiceController::class, 'deliveryFailed');

        $this->assertSame($expected, $method->invoke(new InvoiceController(), $response));
    }

    public static function resultShapeProvider(): array
    {
        return [
            'storage success' => [['s3' => ['uploaded' => true]], false],
            'email success' => [['email' => ['sent' => true]], false],
            'storage failure' => [['s3' => ['uploaded' => false]], true],
            'email failure' => [['email' => ['sent' => false]], true],
            'zapier failure shape' => [['zapier' => ['uploaded' => false, 'reason' => null, 'message' => null]], true],
            'neither key' => [['ftp' => ['message' => 'ok']], true],
            'empty result' => [['ftp' => []], true],
            'truthy string is not success' => [['ftp' => ['uploaded' => 'true']], true],
            'null is not success' => [['ftp' => ['uploaded' => null]], true],
            'one failure among successes' => [['s3' => ['uploaded' => true], 'ftp' => ['uploaded' => true], 'email' => ['sent' => false]], true],
            'all succeed' => [['s3' => ['uploaded' => true], 'webhook' => ['uploaded' => true], 'email' => ['sent' => true]], false],
        ];
    }
}
