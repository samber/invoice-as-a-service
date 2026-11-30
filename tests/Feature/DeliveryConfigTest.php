<?php

namespace Tests\Feature;

use App\Helpers\Delivery;
use App\Helpers\Storage;
use App\Mail\InvoiceMail;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\LocalServers;
use Tests\TestCase;

/**
 * Instance-wide delivery settings (DELIVERY_* env vars, config/delivery.php) and the
 * PER_REQUEST_STORAGE_ENABLED switch that locks delivery settings out of the request body.
 */
class DeliveryConfigTest extends TestCase
{
    use LocalServers;

    private static string $ftpDir;
    private static int $ftpPort;
    private static string $captureFile;
    private static string $baseUrl;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        self::$ftpDir = sys_get_temp_dir() . '/ias-delivery-test-' . getmypid();
        mkdir(self::$ftpDir, 0777, true);
        self::$ftpPort = self::startFtpServer(self::$ftpDir);

        // Outside $ftpDir, which the FTP assertions expect to hold uploads only.
        self::$captureFile = sys_get_temp_dir() . '/ias-delivery-test-' . getmypid() . '-requests.jsonl';
        self::$baseUrl = self::startHttpServer(self::$captureFile);
    }

    /** @return array[] requests received by the HTTP stand-in since setUp */
    private function captured(): array
    {
        $lines = array_filter(explode("\n", file_get_contents(self::$captureFile)));

        return array_map(fn ($line) => json_decode($line, true), array_values($lines));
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

    private function envFtp(array $override = []): void
    {
        config(['delivery.ftp' => $override + [
            'host' => '127.0.0.1',
            'port' => (string) self::$ftpPort,
            'ssl' => 'false',
            'passive' => 'true',
            'username' => 'user',
            'password' => 'pass',
            'path' => self::$ftpDir,
        ]]);
    }

    protected function tearDown(): void
    {
        Validator::fakeDnsLookups(false);
        parent::tearDown();
    }

    /**
     * URL of the HTTP stand-in under a hostname: `active_url` rejects IP literals, and
     * Validator::fakeDnsLookups() makes the hostname pass without a real DNS query.
     */
    private function localhostUrl(string $path): string
    {
        return str_replace('127.0.0.1', 'localhost', self::$baseUrl) . $path;
    }

    // --- per-request switch -------------------------------------------------

    public function testPerRequestDeliveryIsEnabledByDefault(): void
    {
        $this->assertTrue(config('delivery.per_request_enabled'));
    }

    /**
     * Loads config/delivery.php with the given env values (null unsets a variable).
     *
     * @param array<string, ?string> $env
     */
    private function loadDeliveryConfig(array $env): array
    {
        $previous = [];
        foreach ($env as $name => $value) {
            $previous[$name] = getenv($name);
            $value === null ? putenv($name) : putenv("{$name}={$value}");
        }

        try {
            return require base_path('config/delivery.php');
        } finally {
            foreach ($previous as $name => $value) {
                $value === false ? putenv($name) : putenv("{$name}={$value}");
            }
        }
    }

    #[DataProvider('switchValueProvider')]
    public function testPerRequestSwitchParsesEnvValue(?string $env, bool $expected): void
    {
        $config = $this->loadDeliveryConfig(['PER_REQUEST_STORAGE_ENABLED' => $env]);

        $this->assertSame($expected, $config['per_request_enabled']);
    }

    public static function switchValueProvider(): array
    {
        return [
            'unset' => [null, true],
            'empty (as left in .env.dist)' => ['', true],
            'true' => ['true', true],
            '1' => ['1', true],
            'false' => ['false', false],
            '0' => ['0', false],
            'off' => ['off', false],
            'garbage fails closed' => ['maybe', false],
            'FALSE' => ['FALSE', false],
            'no' => ['no', false],
            'padded false' => [' false ', false],
            'truncated true fails closed' => ['tru', false],
        ];
    }

    /** The switch was renamed without a fallback: the old variable no longer has any effect. */
    public function testPreviousSwitchNameIsIgnored(): void
    {
        $config = $this->loadDeliveryConfig(['PER_REQUEST_STORAGE_ENABLED' => null, 'DELIVERY_PER_REQUEST_ENABLED' => 'false']);

        $this->assertTrue($config['per_request_enabled']);
    }

    public function testDisabledSwitchRejectsEmailInBody(): void
    {
        Mail::fake();
        config(['delivery.per_request_enabled' => false]);

        $this->postJson('/api/invoice/generate', $this->payload(['email' => ['to' => 'john@customer.test']]))
            ->assertStatus(422)
            ->assertJsonStructure(['delivery']);

        Mail::assertNothingSent();
    }

    #[DataProvider('bodyChannelProvider')]
    public function testDisabledSwitchRejectsEveryChannelInBody(array $channel, string $errorKey = 'delivery'): void
    {
        config(['delivery.per_request_enabled' => false]);

        $this->postJson('/api/invoice/generate', $this->payload($channel))
            ->assertStatus(422)
            ->assertJsonStructure([$errorKey]);
    }

    public static function bodyChannelProvider(): array
    {
        return [
            's3' => [['s3' => ['presigned_url' => 'https://bucket.example.com/a.pdf']]],
            'ftp' => [['ftp' => ['host' => 'ftp.example.com']]],
            'webhook' => [['webhook' => ['url' => 'https://hook.example.com']]],
            'zapier' => [['zapier' => ['zap_url' => 'https://hooks.zapier.com/hooks/catch/1/2']]],
            'email' => [['email' => ['to' => 'a@b.test']]],
            // Rejected as malformed before the switch is checked.
            'non-array value' => [['ftp' => 'ftp.example.com'], 'ftp'],
        ];
    }

    public function testDisabledSwitchRejectsBodyChannelEvenWhenEnvConfiguresIt(): void
    {
        $this->envFtp();
        config(['delivery.per_request_enabled' => false]);

        $this->postJson('/api/invoice/generate', $this->payload(['ftp' => ['host' => 'evil.example.com']]))
            ->assertStatus(422);

        $this->assertSame([], glob(self::$ftpDir . '/*'));
    }

    public function testDisabledSwitchAcceptsBodyWithOnlyNullChannelValues(): void
    {
        config(['delivery.per_request_enabled' => false]);

        $this->postJson('/api/invoice/generate', $this->payload(['s3' => ['presigned_url' => null]]))
            ->assertStatus(201)
            ->assertHeader('Content-Type', 'application/pdf');
    }

    public function testDisabledSwitchStillRunsEnvConfiguredChannels(): void
    {
        Mail::fake();
        config(['delivery.per_request_enabled' => false, 'delivery.email.to' => 'ops@instance.test']);

        $this->postJson('/api/invoice/generate', $this->payload())
            ->assertStatus(201)
            ->assertJsonPath('email.sent', true)
            ->assertJsonPath('email.recipients', ['ops@instance.test']);

        Mail::assertSent(InvoiceMail::class, fn (InvoiceMail $mail) => $mail->hasTo('ops@instance.test'));
    }

    // --- env defaults -------------------------------------------------------

    public function testNothingIsDeliveredWithoutBodyOrEnv(): void
    {
        Mail::fake();

        $this->postJson('/api/invoice/generate', $this->payload())
            ->assertStatus(201)
            ->assertHeader('Content-Type', 'application/pdf');

        Mail::assertNothingSent();
    }

    public function testEnvEmailIsSentWithoutBodyOption(): void
    {
        Mail::fake();
        config(['delivery.email' => [
            'to' => 'ops@instance.test',
            'cc' => ' a@instance.test, ,b@instance.test ',
            'bcc' => 'archive@instance.test',
            'template' => 'default',
        ]]);

        $this->postJson('/api/invoice/generate', $this->payload())
            ->assertStatus(201)
            ->assertJsonPath('email.recipients', ['ops@instance.test', 'a@instance.test', 'b@instance.test', 'archive@instance.test']);
    }

    #[DataProvider('blankEnvProvider')]
    public function testBlankEnvValuesAreTreatedAsUnset(mixed $blank): void
    {
        Mail::fake();
        config(['delivery.email' => ['to' => $blank, 'cc' => $blank, 'bcc' => $blank, 'template' => $blank]]);
        config(['delivery.ftp.host' => $blank, 'delivery.webhook.url' => $blank, 'delivery.zapier.zap_url' => $blank]);

        $this->postJson('/api/invoice/generate', $this->payload())
            ->assertStatus(201)
            ->assertHeader('Content-Type', 'application/pdf');

        Mail::assertNothingSent();
    }

    public static function blankEnvProvider(): array
    {
        return ['empty string' => [''], 'null' => [null], 'spaces' => ['   ']];
    }

    public function testBodyRecipientReplacesEveryEnvRecipient(): void
    {
        Mail::fake();
        config(['delivery.email' => ['to' => 'ops@instance.test', 'cc' => 'cc@instance.test', 'bcc' => 'bcc@instance.test']]);

        $this->postJson('/api/invoice/generate', $this->payload(['email' => ['to' => 'john@customer.test']]))
            ->assertStatus(201)
            ->assertJsonPath('email.recipients', ['john@customer.test']);
    }

    public function testBodyListReplacesEnvListInsteadOfAppending(): void
    {
        Mail::fake();
        config(['delivery.email' => ['to' => 'ops@instance.test', 'cc' => 'cc@instance.test']]);

        $this->postJson('/api/invoice/generate', $this->payload(['email' => ['to' => 'john@customer.test', 'cc' => ['mine@customer.test']]]))
            ->assertStatus(201)
            ->assertJsonPath('email.recipients', ['john@customer.test', 'mine@customer.test']);
    }

    public function testBodyCcAloneDoesNotMailEnvRecipient(): void
    {
        Mail::fake();
        config(['delivery.email' => ['to' => 'ops@instance.test']]);

        $this->postJson('/api/invoice/generate', $this->payload(['email' => ['cc' => ['mine@customer.test']]]))
            ->assertStatus(422)
            ->assertJsonStructure(['email.to']);

        Mail::assertNothingSent();
    }

    public function testBodyFtpHostAloneIsRejectedInsteadOfUsingEnvLogin(): void
    {
        $this->envFtp();

        $this->postJson('/api/invoice/generate', $this->payload(['ftp' => ['host' => '127.0.0.1', 'port' => self::$ftpPort]]))
            ->assertStatus(422)
            ->assertJsonStructure(['ftp.username', 'ftp.password', 'ftp.path']);

        $this->assertSame([], glob(self::$ftpDir . '/*'));
    }

    public function testBodyFtpPathAloneDoesNotUploadWithEnvLogin(): void
    {
        $this->envFtp();

        $this->postJson('/api/invoice/generate', $this->payload(['ftp' => ['path' => self::$ftpDir . '/elsewhere']]))
            ->assertStatus(422)
            ->assertJsonStructure(['ftp.host']);

        $this->assertSame([], glob(self::$ftpDir . '/*'));
    }

    public function testCompleteBodyFtpRunsWithoutEnvValues(): void
    {
        $this->envFtp(['password' => 'env-only-password']);

        $this->postJson('/api/invoice/generate', $this->payload(['ftp' => [
            'host' => '127.0.0.1',
            'port' => self::$ftpPort,
            'username' => 'user',
            'password' => 'pass',
            'path' => self::$ftpDir,
        ]]))
            ->assertStatus(201)
            ->assertJsonPath('ftp.uploaded', true);

        $this->assertCount(1, glob(self::$ftpDir . '/invoice_INV-42_*.pdf'));
    }

    public function testBodyFtpPasswordAloneStillUsesEnvHost(): void
    {
        $this->envFtp(['password' => 'env-password']);

        $this->postJson('/api/invoice/generate', $this->payload(['ftp' => ['password' => 'pass']]))
            ->assertStatus(201)
            ->assertJsonPath('ftp.uploaded', true);

        $this->assertCount(1, glob(self::$ftpDir . '/invoice_INV-42_*.pdf'));
    }

    public function testBodyWebhookUrlDoesNotReceiveEnvHeaders(): void
    {
        config(['delivery.webhook' => ['url' => $this->localhostUrl('/env-hook'), 'headers' => '{"x-env-token":"env-token"}']]);

        // A request-supplied webhook URL must be https, which the http stand-in cannot serve: merge the
        // settings as the controller does and deliver them through Storage.
        $settings = Delivery::withDefaults(['webhook' => ['url' => $this->localhostUrl('/body-hook')]])['webhook'];
        $result = (new Storage("%PDF-1.4\n"))->uploadWebhook($settings, 'invoice.pdf', []);
        $this->assertTrue($result['uploaded']);

        $requests = $this->captured();
        $this->assertCount(1, $requests);
        $this->assertSame('/body-hook', $requests[0]['path']);
        $this->assertArrayNotHasKey('X-Env-Token', $requests[0]['headers']);
        $this->assertArrayNotHasKey('x-env-token', $requests[0]['headers']);
    }

    public function testEnvWebhookReceivesEnvHeaders(): void
    {
        Validator::fakeDnsLookups();
        config(['delivery.webhook' => ['url' => $this->localhostUrl('/env-hook'), 'headers' => '{"x-env-token":"env-token"}']]);

        $this->postJson('/api/invoice/generate', $this->payload())
            ->assertStatus(201)
            ->assertJsonPath('webhook.uploaded', true);

        $request = $this->captured()[0];
        $this->assertSame('/env-hook', $request['path']);
        $this->assertSame('env-token', array_change_key_case($request['headers'])['x-env-token']);
    }

    public function testNullBodyValueDoesNotEraseEnvValue(): void
    {
        Mail::fake();
        config(['delivery.email.to' => 'ops@instance.test']);

        $this->postJson('/api/invoice/generate', $this->payload(['email' => ['to' => null]]))
            ->assertStatus(201)
            ->assertJsonPath('email.recipients', ['ops@instance.test']);
    }

    public function testEnvFtpUploadsWithoutBodyOption(): void
    {
        $this->envFtp();

        $response = $this->postJson('/api/invoice/generate', $this->payload());

        $response->assertStatus(201)->assertJsonPath('ftp.uploaded', true);
        $files = glob(self::$ftpDir . '/invoice_INV-42_*.pdf');
        $this->assertCount(1, $files);
        $this->assertStringStartsWith('%PDF-', file_get_contents($files[0]));
    }

    public function testBodyFtpPasswordOverridesEnvPassword(): void
    {
        $this->envFtp();

        $this->postJson('/api/invoice/generate', $this->payload(['ftp' => ['password' => 'wrong']]))
            ->assertStatus(201)
            ->assertJsonPath('ftp.uploaded', false);

        $this->assertSame([], glob(self::$ftpDir . '/*'));
    }

    public function testEnvValuesAreValidatedLikeBodyValues(): void
    {
        Mail::fake();
        config(['delivery.email.to' => 'not-an-email']);

        $this->postJson('/api/invoice/generate', $this->payload())
            ->assertStatus(422)
            ->assertJsonStructure(['email.to']);

        Mail::assertNothingSent();
    }

    public function testMalformedEnvWebhookHeadersFailLoudly(): void
    {
        config(['delivery.webhook' => ['url' => 'https://hook.example.com', 'headers' => '{not json']]);
        $this->withoutExceptionHandling();

        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('DELIVERY_WEBHOOK_HEADERS');

        $this->postJson('/api/invoice/generate', $this->payload());
    }

    public function testEnvWebhookHeadersMustBeAJsonObject(): void
    {
        config(['delivery.webhook' => ['url' => 'https://hook.example.com', 'headers' => '"just a string"']]);
        $this->withoutExceptionHandling();

        $this->expectException(\UnexpectedValueException::class);

        $this->postJson('/api/invoice/generate', $this->payload());
    }
}
