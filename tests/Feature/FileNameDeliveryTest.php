<?php

namespace Tests\Feature;

use App\Helpers\Storage;
use App\Mail\InvoiceMail;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Validator;
use Tests\Support\LocalServers;
use Tests\TestCase;

/**
 * The file name derived from the invoice `id` and `zapier.filename` is flat, printable ASCII on
 * every channel, while the `id` itself stays untouched in the PDF and the email.
 */
class FileNameDeliveryTest extends TestCase
{
    use LocalServers;

    private const NAME_PATTERN = '/^invoice_[A-Za-z0-9._-]+_\d+\.pdf$/';
    private const INJECTION_ID = "x\"; name=\"request\r\nX-Injected: 1";
    private const PDF = "%PDF-1.4 fake document\n";

    private static string $workDir;
    private static string $ftpDir;
    private static int $ftpPort;
    private static string $captureFile;
    private static string $baseUrl;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        self::$workDir = sys_get_temp_dir() . '/ias-filename-test-' . getmypid();
        self::$ftpDir = self::$workDir . '/ftp';
        mkdir(self::$ftpDir, 0777, true);
        self::$ftpPort = self::startFtpServer(self::$ftpDir);

        self::$captureFile = self::$workDir . '/requests.jsonl';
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
        foreach (glob(self::$ftpDir . '/*') as $entry) {
            is_dir($entry) ? rmdir($entry) : unlink($entry);
        }
        file_put_contents(self::$captureFile, '');
        // `active_url` rejects IP literals: a hostname plus a faked DNS lookup stands in for a real one.
        Validator::fakeDnsLookups();
    }

    protected function tearDown(): void
    {
        Validator::fakeDnsLookups(false);
        parent::tearDown();
    }

    private function captured(): array
    {
        $lines = array_filter(explode("\n", file_get_contents(self::$captureFile)));

        return array_map(fn ($line) => json_decode($line, true), array_values($lines));
    }

    private function localhostUrl(string $path): string
    {
        return str_replace('127.0.0.1', 'localhost', self::$baseUrl) . $path;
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

    private function ftp(): array
    {
        return ['ftp' => [
            'host' => '127.0.0.1',
            'port' => self::$ftpPort,
            'username' => 'user',
            'password' => 'pass',
            'path' => self::$ftpDir,
        ]];
    }

    // --- FTP ------------------------------------------------------------------

    public function testFtpIdWithSlashesCreatesNoSubdirectory(): void
    {
        $response = $this->postJson('/api/invoice/generate', $this->payload(['id' => 'x/a/b/c'] + $this->ftp()));

        $response->assertStatus(201)->assertJsonPath('ftp.uploaded', true);

        $entries = array_map('basename', glob(self::$ftpDir . '/*'));
        $this->assertCount(1, $entries, 'one flat file and no directory: ' . implode(', ', $entries));
        $this->assertFileExists(self::$ftpDir . '/' . $entries[0]);
        $this->assertFalse(is_dir(self::$ftpDir . '/' . $entries[0]));
        $this->assertMatchesRegularExpression('/^invoice_x_a_b_c_\d+\.pdf$/', $entries[0]);
        $this->assertSame(self::$ftpDir . '/' . $entries[0], $response->json('ftp.path'));
    }

    public function testFtpTraversalIdStaysFlat(): void
    {
        $response = $this->postJson('/api/invoice/generate', $this->payload(['id' => '../../etc/passwd'] + $this->ftp()));

        $response->assertStatus(201)->assertJsonPath('ftp.uploaded', true);
        $entries = array_map('basename', glob(self::$ftpDir . '/*'));
        $this->assertCount(1, $entries);
        $this->assertMatchesRegularExpression('/^invoice_etc_passwd_\d+\.pdf$/', $entries[0]);
    }

    public function testFtpPlainIdKeepsItsName(): void
    {
        $this->postJson('/api/invoice/generate', $this->payload($this->ftp()))->assertStatus(201);

        $this->assertCount(1, glob(self::$ftpDir . '/invoice_INV-42_*.pdf'));
    }

    // --- webhook --------------------------------------------------------------

    public function testWebhookMultipartFilenameCarriesNoQuoteOrNewline(): void
    {
        config(['delivery.webhook' => ['url' => $this->localhostUrl('/hook'), 'headers' => null]]);

        $this->postJson('/api/invoice/generate', $this->payload(['id' => self::INJECTION_ID]))
            ->assertStatus(201)
            ->assertJsonPath('webhook.uploaded', true);

        $request = $this->captured()[0];
        $name = $request['files']['file']['name'];
        $this->assertMatchesRegularExpression(self::NAME_PATTERN, $name);
        $this->assertStringNotContainsString('X-Injected: 1', json_encode($request['headers']));
        // The part named "request" is still the JSON body, not a part forged through the file name.
        $this->assertArrayHasKey('request', $request['fields']);
        $this->assertSame(self::INJECTION_ID, json_decode($request['fields']['request'], true)['id']);
        $this->assertSame(['file'], array_keys($request['files']));
    }

    public function testWebhookReceivesSanitizedSlashAndUnicodeName(): void
    {
        config(['delivery.webhook' => ['url' => $this->localhostUrl('/hook'), 'headers' => null]]);

        $this->postJson('/api/invoice/generate', $this->payload(['id' => 'INV/2024 é']))->assertStatus(201);

        $this->assertMatchesRegularExpression('/^invoice_INV_2024_e_\d+\.pdf$/', $this->captured()[0]['files']['file']['name']);
    }

    // --- Zapier ---------------------------------------------------------------

    public function testZapierMultipartFilenameCarriesNoQuoteOrNewline(): void
    {
        $result = (new Storage(self::PDF))->uploadZapier(
            ['zap_url' => self::$baseUrl . '/zap', 'filename' => self::INJECTION_ID],
            'invoice_default.pdf',
            ['id' => 'INV-1'],
        );

        $this->assertTrue($result['uploaded']);
        $request = $this->captured()[0];
        $this->assertSame('x_name_request_X-Injected_1', $request['files']['file']['name']);
        $this->assertSame('x_name_request_X-Injected_1', $request['fields']['filename']);
        $this->assertSame(['file'], array_keys($request['files']));
        $this->assertSame(['id' => 'INV-1'], json_decode($request['fields']['request'], true));
    }

    public function testZapierFilenameKeepsAnExtensionTheCallerSupplied(): void
    {
        (new Storage(self::PDF))->uploadZapier(
            ['zap_url' => self::$baseUrl . '/zap', 'filename' => 'invoice 42.pdf'],
            'invoice_default.pdf',
            ['id' => 'INV-1'],
        );

        $this->assertSame('invoice_42.pdf', $this->captured()[0]['files']['file']['name']);
    }

    public function testZapierFilenameWithoutExtensionGetsNone(): void
    {
        (new Storage(self::PDF))->uploadZapier(
            ['zap_url' => self::$baseUrl . '/zap', 'filename' => 'invoice-42'],
            'invoice_default.pdf',
            ['id' => 'INV-1'],
        );

        $this->assertSame('invoice-42', $this->captured()[0]['files']['file']['name']);
    }

    public function testZapierUnusableFilenameFallsBackToTheDefaultName(): void
    {
        (new Storage(self::PDF))->uploadZapier(
            ['zap_url' => self::$baseUrl . '/zap', 'filename' => '../..'],
            'invoice_default.pdf',
            ['id' => 'INV-1'],
        );

        $this->assertSame('invoice_default.pdf', $this->captured()[0]['files']['file']['name']);
    }

    // --- email and the id itself ---------------------------------------------------

    public function testEmailAttachmentIsSanitizedWhileSubjectAndBodyKeepTheId(): void
    {
        Mail::fake();
        $id = 'INV/2024 é';

        $this->postJson('/api/invoice/generate', $this->payload([
            'id' => $id,
            'company' => ['email' => 'billing@company.test'],
            'email' => ['to' => 'john@customer.test'],
        ]))->assertStatus(201)->assertJsonPath('email.sent', true);

        Mail::assertSent(InvoiceMail::class, function (InvoiceMail $mail) use ($id) {
            $this->assertSame("Invoice {$id} from Company Inc", $mail->envelope()->subject);
            $this->assertStringContainsString(htmlspecialchars($id, ENT_QUOTES), $mail->render());
            $this->assertMatchesRegularExpression('/^invoice_INV_2024_e_\d+\.pdf$/', $mail->attachments()[0]->as);

            return true;
        });
    }

    public function testResponseAndValidationOfTheIdAreUnchanged(): void
    {
        // Free text is still accepted as an id: only the file name derived from it is restricted.
        $this->postJson('/api/invoice/generate', $this->payload(['id' => '請求書 / ../ "quoted"']))
            ->assertStatus(201);
    }
}
