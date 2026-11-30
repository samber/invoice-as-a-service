<?php

namespace Tests\Feature;

use App\Mail\InvoiceMail;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\LocalServers;
use Tests\TestCase;

/**
 * A request body can add or replace deliveries through the documented rules, but it can never
 * leave a destination configured with DELIVERY_* env vars undelivered while returning success.
 * Every case runs with the instance FTP server, webhook and mailbox configured.
 */
class EnvDeliverySuppressionTest extends TestCase
{
    use LocalServers;

    private const ENV_TO = 'ops@instance.test';
    private const ENV_BCC = 'archive@instance.test';
    private const ENV_TOKEN = 'env-token';

    private static string $ftpDir;
    private static int $ftpPort;
    private static string $captureFile;
    private static string $baseUrl;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        self::$ftpDir = sys_get_temp_dir() . '/ias-env-suppression-test-' . getmypid();
        mkdir(self::$ftpDir, 0777, true);
        self::$ftpPort = self::startFtpServer(self::$ftpDir);

        // Outside $ftpDir, which the FTP assertions expect to hold uploads only.
        self::$captureFile = sys_get_temp_dir() . '/ias-env-suppression-test-' . getmypid() . '-requests.jsonl';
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
        foreach (glob(self::$ftpDir . '/*') as $file) {
            unlink($file);
        }

        Mail::fake();
        // The env webhook URL uses the "localhost" hostname: `active_url` rejects IP literals.
        Validator::fakeDnsLookups();
        config(['delivery' => [
            'per_request_enabled' => true,
            'ftp' => [
                'host' => '127.0.0.1',
                'port' => (string) self::$ftpPort,
                'ssl' => 'false',
                'passive' => 'true',
                'username' => 'user',
                'password' => 'pass',
                'path' => self::$ftpDir,
            ],
            'webhook' => [
                'url' => str_replace('127.0.0.1', 'localhost', self::$baseUrl) . '/env-hook',
                'headers' => json_encode(['x-env-token' => self::ENV_TOKEN]),
            ],
            // No zapier env destination: its URL must be on hooks.zapier.com, which tests cannot reach.
            'zapier' => [],
            'email' => ['to' => self::ENV_TO, 'bcc' => self::ENV_BCC],
        ]]);
    }

    protected function tearDown(): void
    {
        Validator::fakeDnsLookups(false);
        parent::tearDown();
    }

    private function payload(array $delivery): array
    {
        return [
            'id' => 'INV-42',
            'currency' => 'EUR',
            'lang' => 'en',
            'date' => 1700000000,
            'due_date' => 1702592000,
            'items' => [['title' => 'Consulting', 'price' => 100, 'quantity' => 2, 'tax' => 20]],
            'customer' => ['summary' => 'Customer Inc', 'address_line_1' => '1 Customer street'],
            'company' => ['summary' => 'Company Inc', 'address_line_1' => '1 Company street'],
        ] + $delivery;
    }

    private function generate(array $delivery, bool $perRequestEnabled = true): TestResponse
    {
        config(['delivery.per_request_enabled' => $perRequestEnabled]);

        return $this->postJson('/api/invoice/generate', $this->payload($delivery));
    }

    /** @return array[] requests received by the HTTP stand-in since setUp */
    private function captured(): array
    {
        $lines = array_filter(explode("\n", file_get_contents(self::$captureFile)));

        return array_map(fn ($line) => json_decode($line, true), array_values($lines));
    }

    private function assertNothingDelivered(): void
    {
        Mail::assertNothingSent();
        $this->assertSame([], glob(self::$ftpDir . '/*'));
        $this->assertSame([], $this->captured());
    }

    /** Every env destination ran: env FTP upload, env webhook with its auth header, env mail with its BCC. */
    private function assertEnvDeliveriesRan(TestResponse $response): void
    {
        $response->assertStatus(201)
            ->assertJsonPath('ftp.uploaded', true)
            ->assertJsonPath('webhook.uploaded', true)
            ->assertJsonPath('email.sent', true)
            ->assertJsonPath('email.recipients', [self::ENV_TO, self::ENV_BCC]);

        $this->assertCount(1, glob(self::$ftpDir . '/invoice_INV-42_*.pdf'));

        $requests = $this->captured();
        $this->assertCount(1, $requests);
        $this->assertSame('/env-hook', $requests[0]['path']);
        $this->assertSame(self::ENV_TOKEN, array_change_key_case($requests[0]['headers'])['x-env-token'] ?? null);

        Mail::assertSent(InvoiceMail::class, fn (InvoiceMail $mail) => $mail->hasTo(self::ENV_TO) && $mail->hasBcc(self::ENV_BCC));
    }

    public function testEnvDeliveriesRunWithoutDeliveryInBody(): void
    {
        $this->assertEnvDeliveriesRan($this->generate([]));
    }

    // --- a channel value that is not an object -------------------------------

    /** JSON values of a channel key that are neither an object nor null. */
    public static function nonObjectProvider(): array
    {
        return [
            'email false' => ['email', false],
            'email 0' => ['email', 0],
            'email 1' => ['email', 1],
            'email true' => ['email', true],
            'email string' => ['email', 'x'],
            'email "0"' => ['email', '0'],
            'email list' => ['email', ['john@customer.test']],
            'ftp 0' => ['ftp', 0],
            'ftp false' => ['ftp', false],
            'webhook false' => ['webhook', false],
            'webhook list of objects' => ['webhook', [['url' => 'https://hook.customer.test']]],
            'zapier 0' => ['zapier', 0],
            's3 true' => ['s3', true],
            'email float' => ['email', 1.5],
        ];
    }

    #[DataProvider('nonObjectProvider')]
    public function testNonObjectChannelIsRejectedWhenPerRequestIsEnabled(string $channel, mixed $value): void
    {
        $this->generate([$channel => $value])
            ->assertStatus(422)
            ->assertExactJson([$channel => ["The {$channel} field must be an object."]]);

        $this->assertNothingDelivered();
    }

    #[DataProvider('nonObjectProvider')]
    public function testNonObjectChannelIsRejectedWhenPerRequestIsDisabled(string $channel, mixed $value): void
    {
        $this->generate([$channel => $value], perRequestEnabled: false)
            ->assertStatus(422)
            ->assertExactJson([$channel => ["The {$channel} field must be an object."]]);

        $this->assertNothingDelivered();
    }

    // --- values that carry nothing --------------------------------------------

    /** Bodies whose delivery values all count as absent: env destinations run unchanged, in both modes. */
    public static function absentProvider(): array
    {
        return [
            'email null' => [['email' => null]],
            // ConvertEmptyStringsToNull turns "" into null before the controller.
            'zapier empty string' => [['zapier' => '']],
            'email empty string' => [['email' => '']],
            'email empty array or object' => [['email' => []]],
            'ftp empty object' => [['ftp' => new \stdClass()]],
            'email template null' => [['email' => ['template' => null]]],
            'email to cc bcc null' => [['email' => ['to' => null, 'cc' => null, 'bcc' => null]]],
            'ftp password empty string' => [['ftp' => ['password' => '']]],
            'ftp host null' => [['ftp' => ['host' => null, 'port' => null, 'path' => null]]],
            'webhook url null' => [['webhook' => ['url' => null, 'headers' => null]]],
            'webhook url empty string' => [['webhook' => ['url' => '']]],
        ];
    }

    #[DataProvider('absentProvider')]
    public function testAbsentValuesKeepEnvDeliveriesWhenPerRequestIsEnabled(array $delivery): void
    {
        $this->assertEnvDeliveriesRan($this->generate($delivery));
    }

    #[DataProvider('absentProvider')]
    public function testAbsentValuesKeepEnvDeliveriesWhenPerRequestIsDisabled(array $delivery): void
    {
        $this->assertEnvDeliveriesRan($this->generate($delivery, perRequestEnabled: false));
    }

    // --- empty fields that do not choose a destination -------------------------

    /** Empty non-destination fields mean "not provided": they never erase an env value. */
    public static function emptyNonDestinationProvider(): array
    {
        return [
            'webhook headers {}' => [['webhook' => ['headers' => new \stdClass()]]],
            'webhook headers []' => [['webhook' => ['headers' => []]]],
            'ftp password []' => [['ftp' => ['password' => []]]],
            'ftp username {}' => [['ftp' => ['username' => new \stdClass()]]],
            'email template []' => [['email' => ['template' => []]]],
        ];
    }

    #[DataProvider('emptyNonDestinationProvider')]
    public function testEmptyNonDestinationFieldKeepsEnvValues(array $delivery): void
    {
        $this->assertEnvDeliveriesRan($this->generate($delivery));
    }

    // --- body destinations that leave the env destination undelivered ----------

    /** Bodies that set a destination field, which drops the env channel, but miss the key field. */
    public static function incompleteDestinationProvider(): array
    {
        return [
            'email bcc empty' => [['email' => ['bcc' => []]], 'email.to'],
            'email cc empty' => [['email' => ['cc' => []]], 'email.to'],
            'email cc and bcc empty' => [['email' => ['cc' => [], 'bcc' => []]], 'email.to'],
            'email cc only' => [['email' => ['cc' => ['mine@customer.test']]], 'email.to'],
            'email bcc only' => [['email' => ['bcc' => ['mine@customer.test']]], 'email.to'],
            'ftp path only' => [['ftp' => ['path' => '/elsewhere']], 'ftp.host'],
            'ftp port only' => [['ftp' => ['port' => 2121]], 'ftp.host'],
            'ftp port zero' => [['ftp' => ['port' => 0]], 'ftp.host'],
        ];
    }

    #[DataProvider('incompleteDestinationProvider')]
    public function testIncompleteBodyDestinationIsRejectedInsteadOfSkippingEnvDelivery(array $delivery, string $errorKey): void
    {
        $response = $this->generate($delivery)->assertStatus(422);

        $this->assertSame([$errorKey], array_keys($response->json()));
        $this->assertNothingDelivered();
    }

    public function testIncompleteBodyDestinationWithoutEnvDestinationStillDeliversNothing(): void
    {
        config(['delivery.email' => [], 'delivery.ftp' => [], 'delivery.webhook' => []]);

        $this->generate(['email' => ['bcc' => []], 'ftp' => ['path' => '/elsewhere']])
            ->assertStatus(201)
            ->assertHeader('Content-Type', 'application/pdf');

        $this->assertNothingDelivered();
    }

    public function testCompleteBodyDestinationReplacesEnvChannel(): void
    {
        $response = $this->generate(['email' => ['to' => 'john@customer.test', 'bcc' => []]]);

        $response->assertStatus(201)->assertJsonPath('email.recipients', ['john@customer.test']);
        Mail::assertSent(InvoiceMail::class, fn (InvoiceMail $mail) => $mail->hasTo('john@customer.test') && !$mail->hasBcc(self::ENV_BCC));
        // The other env channels still run.
        $response->assertJsonPath('ftp.uploaded', true)->assertJsonPath('webhook.uploaded', true);
    }

    // --- FTP TLS -----------------------------------------------------------------

    public function testBodyCannotTurnOffEnvFtpTls(): void
    {
        config(['delivery.ftp.ssl' => 'true']);

        $this->generate(['ftp' => ['ssl' => false]])
            ->assertStatus(422)
            ->assertExactJson(['ftp.ssl' => ['The ftp.ssl field cannot turn off TLS for the instance FTP server.']]);

        $this->assertNothingDelivered();
    }

    public function testBodyFtpSslFalseIsAcceptedWhenEnvDoesNotUseTls(): void
    {
        $this->assertEnvDeliveriesRan($this->generate(['ftp' => ['ssl' => false]]));
    }

    public function testBodyFtpSslFalseIsAcceptedWithItsOwnDestination(): void
    {
        config(['delivery.ftp.ssl' => 'true', 'delivery.ftp.password' => 'env-only-password']);

        $this->generate(['ftp' => [
            'host' => '127.0.0.1',
            'port' => self::$ftpPort,
            'ssl' => false,
            'username' => 'user',
            'password' => 'pass',
            'path' => self::$ftpDir,
        ]])
            ->assertStatus(201)
            ->assertJsonPath('ftp.uploaded', true);
    }

    // --- locked mode -------------------------------------------------------------

    /** Every channel with a non-null field counts as carried by the body, however empty or falsy. */
    public static function lockedProvider(): array
    {
        return [
            'email bcc empty' => [['email' => ['bcc' => []]]],
            'email cc empty' => [['email' => ['cc' => []]]],
            'webhook headers {}' => [['webhook' => ['headers' => new \stdClass()]]],
            'ftp ssl false' => [['ftp' => ['ssl' => false]]],
            'ftp port zero' => [['ftp' => ['port' => 0]]],
            'ftp passive false' => [['ftp' => ['passive' => false]]],
            'email template empty array' => [['email' => ['template' => []]]],
            'email to "0"' => [['email' => ['to' => '0']]],
        ];
    }

    #[DataProvider('lockedProvider')]
    public function testDisabledSwitchRejectsEveryNonNullField(array $delivery): void
    {
        $response = $this->generate($delivery, perRequestEnabled: false)->assertStatus(422);

        $this->assertSame(['delivery'], array_keys($response->json()));
        $this->assertNothingDelivered();
    }
}
