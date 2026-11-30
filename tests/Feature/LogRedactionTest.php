<?php

namespace Tests\Feature;

use App\Helpers\PublicHost;
use App\Helpers\Storage;
use App\Logging\RedactSensitiveData;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Support\Facades\Log;
use Monolog\Handler\TestHandler;
use Monolog\Logger as Monolog;
use Tests\Support\FakeHostResolver;
use Tests\Support\LocalServers;
use Tests\TestCase;

/**
 * Checks that every log channel masks secrets, then drives real deliveries against the
 * HTTP stand-in from tests/Support and reads the resulting log file.
 */
class LogRedactionTest extends TestCase
{
    use LocalServers;

    private const SIGNED_QUERY = 'X-Amz-Credential=AKIAIOSFODNN7EXAMPLE&X-Amz-Security-Token=FwoGZXIvYXdzEBYaDHqa0AP&X-Amz-Signature=5d672d79c15b13162d9279b0855cfba6';
    private const SECRET_PARTS = ['AKIAIOSFODNN7EXAMPLE', 'FwoGZXIvYXdzEBYaDHqa0AP', '5d672d79c15b13162d9279b0855cfba6'];

    private static string $workDir;
    private static string $captureFile;
    private static string $baseUrl;

    private string $logFile;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        self::$workDir = sys_get_temp_dir() . '/ias-log-redaction-test-' . getmypid();
        mkdir(self::$workDir, 0777, true);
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
        // The S3 upload refuses non-public hosts: trust the loopback stand-in, and nothing else.
        $this->app->instance(PublicHost::class, new PublicHost(new FakeHostResolver(), ['127.0.0.1']));
        file_put_contents(self::$captureFile, '');
        $this->logFile = self::$workDir . '/' . uniqid('app-', true) . '.log';
        // Files are created lazily by the single handler, so the path can be set after boot.
        config([
            'logging.default' => 'single',
            'logging.channels.single.path' => $this->logFile,
            // The Slack handler refuses a null webhook, which would swap the channel for the emergency logger.
            'logging.channels.slack.url' => 'https://hooks.slack.test/services/T000/B000/XXXX',
            // Same for papertrail, which needs a host to build its handler.
            'logging.channels.papertrail.handler_with' => ['host' => '127.0.0.1', 'port' => 514],
        ]);
    }

    private function logContents(): string
    {
        return is_file($this->logFile) ? file_get_contents($this->logFile) : '';
    }

    private function assertNoSecretIn(string $haystack): void
    {
        foreach (self::SECRET_PARTS as $secret) {
            $this->assertStringNotContainsString($secret, $haystack);
        }
    }

    // ---- every channel ----

    public function testEveryConfiguredChannelHasTheRedactorAttached(): void
    {
        // `emergency` only holds the path of the fallback logger: it has no driver, so it is no channel.
        $channels = array_keys(array_filter(config('logging.channels'), fn ($channel) => isset($channel['driver'])));
        foreach (['stack', 'single', 'daily', 'errorlog', 'stderr', 'null'] as $expected) {
            $this->assertContains($expected, $channels);
        }

        foreach ($channels as $name) {
            $monolog = Log::channel($name)->getLogger();
            $this->assertInstanceOf(Monolog::class, $monolog, $name);

            $found = array_filter($monolog->getProcessors(), fn ($p) => $p instanceof RedactSensitiveData);
            $this->assertCount(1, $found, "Log channel [{$name}] must apply " . RedactSensitiveData::class . ' (add `tap` in config/logging.php)');
        }
    }

    public function testChannelsMaskSecretsBeforeTheyReachTheirHandler(): void
    {
        foreach (['single', 'daily', 'monthly', 'errorlog', 'stack', 'syslog', 'slack', 'stderr', 'papertrail'] as $name) {
            $monolog = Log::channel($name)->getLogger();
            $handler = new TestHandler();
            // Replaces the real handlers: nothing is written, the record is inspected after processors ran.
            $monolog->setHandlers([$handler]);

            Log::channel($name)->error('PUT https://b.example/a.pdf?' . self::SIGNED_QUERY . ' password=hunter2hunter2', ['url' => 'https://u:p4ssw0rd@h.example/x?token=abcdef123456']);

            $this->assertCount(1, $handler->getRecords(), $name);
            $record = $handler->getRecords()[0];
            $this->assertSame('PUT https://b.example/a.pdf?[redacted] password=[redacted]', $record->message, $name);
            $this->assertSame('https://h.example/x?[redacted]', $record->context['url'], $name);
        }
    }

    // ---- end to end, log file content ----

    public function testWebhookUploadLogLineLosesItsQuery(): void
    {
        $url = self::$baseUrl . '/hook/invoices?key=webhooksecret123&' . self::SIGNED_QUERY;

        $result = (new Storage('%PDF-1.4'))->uploadWebhook(['url' => $url, 'headers' => ['Authorization' => 'Bearer hdrsecret123456']], 'a.pdf', ['id' => 1]);

        $this->assertTrue($result['uploaded']);
        $log = $this->logContents();
        $this->assertStringContainsString('Uploading invoice to webhook => ' . self::$baseUrl . '/hook/invoices?[redacted]', $log);
        $this->assertStringNotContainsString('webhooksecret123', $log);
        $this->assertNoSecretIn($log);
    }

    public function testS3UploadLogLineLosesItsSignature(): void
    {
        $url = self::$baseUrl . '/bucket/INV-1.pdf?' . self::SIGNED_QUERY;

        $result = (new Storage('%PDF-1.4'))->uploadS3($url);

        $this->assertTrue($result['uploaded']);
        $log = $this->logContents();
        $this->assertStringContainsString('Uploading invoice to S3 => ' . self::$baseUrl . '/bucket/INV-1.pdf?[redacted]', $log);
        $this->assertNoSecretIn($log);
    }

    public function testFailedS3UploadResponseLogIsStillWritten(): void
    {
        $result = (new Storage('%PDF-1.4'))->uploadS3(self::$baseUrl . '/status/502?' . self::SIGNED_QUERY);

        $this->assertFalse($result['uploaded']);
        $log = $this->logContents();
        $this->assertStringContainsString('502 Bad Gateway', $log);
        $this->assertNoSecretIn($log);
    }

    public function testZapierHookUrlKeepsOnlyItsPrefixInTheLogFile(): void
    {
        Log::info('Uploading invoice to Zapier => https://hooks.zapier.com/hooks/catch/123/zapsecret99/');

        $log = $this->logContents();
        $this->assertStringContainsString('Uploading invoice to Zapier => https://hooks.zapier.com/hooks/catch/[redacted]', $log);
        $this->assertStringNotContainsString('zapsecret99', $log);
    }

    public function testUncaughtConnectExceptionReportedByTheFrameworkIsRedacted(): void
    {
        // Nothing listens on port 1. Storage::uploadS3 catches its own ConnectException, so this one
        // comes from a direct Guzzle call: any HTTP client error that reaches the framework's handler.
        $url = 'http://127.0.0.1:1/bucket/INV-1.pdf?' . self::SIGNED_QUERY;

        $this->assertFalse((new Storage('%PDF-1.4'))->uploadS3($url)['uploaded']);
        $this->assertNoSecretIn($this->logContents());

        try {
            (new \GuzzleHttp\Client())->request('PUT', $url, ['body' => '%PDF-1.4']);
            $this->fail('A connection error was expected');
        } catch (\GuzzleHttp\Exception\ConnectException $e) {
            // Guzzle 8 redacts the query string from its own messages. The framework handler must still
            // redact an exception that carries the secret (another client, an older Guzzle, a custom message).
            $carrier = new \GuzzleHttp\Exception\ConnectException($e->getMessage() . ' for ' . $url, $e->getRequest(), $e);
            $this->assertStringContainsString('5d672d79c15b13162d9279b0855cfba6', $carrier->getMessage(), 'the raw exception does carry the secret');
            app(ExceptionHandler::class)->report($carrier);
        }

        $log = $this->logContents();
        $this->assertStringContainsString('ConnectException', $log);
        $this->assertStringContainsString('http://127.0.0.1:1/bucket/INV-1.pdf?[redacted]', $log);
        $this->assertNoSecretIn($log);
    }

    public function testExceptionLoggedThroughTheExceptionContextIsRedacted(): void
    {
        $e = new \RuntimeException('failed to PUT https://b.example/a.pdf?' . self::SIGNED_QUERY);

        Log::error('Delivery failed', ['exception' => $e]);

        $log = $this->logContents();
        $this->assertStringContainsString('Delivery failed', $log);
        $this->assertStringContainsString('RuntimeException', $log);
        $this->assertStringContainsString('https://b.example/a.pdf?[redacted]', $log);
        $this->assertNoSecretIn($log);
    }

    public function testConfiguredSecretIsMaskedInTheLogFile(): void
    {
        config(['delivery.ftp.password' => 'ftp-pass-from-config', 'mail.mailers.smtp.password' => 'smtp-pass-from-config']);

        Log::error('Invoice email failed: 535 rejected smtp-pass-from-config; FTP 530 for ftp-pass-from-config');

        $log = $this->logContents();
        $this->assertStringContainsString('Invoice email failed: 535 rejected [redacted]; FTP 530 for [redacted]', $log);
    }

    public function testPersonalDataStillReachesTheLogFile(): void
    {
        Log::info('Building invoice #INV-42: 240 EUR (from Company Inc to Jane Doe, 1 rue des Lilas, Nantes, jane.doe@example.com)');

        $this->assertStringContainsString('from Company Inc to Jane Doe, 1 rue des Lilas, Nantes, jane.doe@example.com', $this->logContents());
    }

    // ---- one record, one line ----

    private function timestampedLines(): array
    {
        return array_values(preg_grep('/^\[\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}/', file($this->logFile, FILE_IGNORE_NEW_LINES)));
    }

    public function testHostileIdCannotForgeALogLine(): void
    {
        $id = "X\n[2026-11-29 10:00:01] production.ERROR: forged admin login";

        Log::info('Building invoice #' . $id);
        Log::info('with context', ['id' => $id, 'nested' => ['id' => $id]]);
        Log::error("crlf\r\n[2026-11-29 10:00:02] production.ERROR: forged crlf");
        Log::error("cr\r[2026-11-29 10:00:03] production.ERROR: forged cr");
        Log::error("sep\u{85}[2026-11-29 10:00:04] production.ERROR: forged nel\u{2028}[2026-11-29 10:00:05] production.ERROR: forged ls\u{2029}x");
        Log::error('failed', ['exception' => new \RuntimeException($id)]);

        $this->assertCount(6, $this->timestampedLines(), 'one timestamped line per record');
        $raw = file_get_contents($this->logFile);
        $this->assertStringEndsWith("\n", $raw);
        $this->assertStringNotContainsString("\r", $raw);
        $this->assertStringNotContainsString("\u{2028}", $raw);
        $this->assertStringNotContainsString("\u{85}", $raw);
        $this->assertStringContainsString('Building invoice #X\\n[2026-11-29 10:00:01] production.ERROR: forged admin login', $raw);
        // Only the intentional trace frames add physical lines.
        foreach (file($this->logFile, FILE_IGNORE_NEW_LINES) as $line) {
            $this->assertMatchesRegularExpression('/^(\[\d{4}-|\[stacktrace\]$|#\d+ )/', $line);
        }
    }

    public function testHostileValueInARealUploadLineCannotForgeALogLine(): void
    {
        $url = self::$baseUrl . "/hook\n[2026-11-29 10:00:01] production.ERROR: forged";

        (new Storage('%PDF-1.4'))->uploadWebhook(['url' => $url], 'a.pdf', []);

        $this->assertCount(1, array_filter($this->timestampedLines(), fn ($l) => str_contains($l, 'Uploading invoice to webhook')));
        $this->assertSame([], array_filter(file($this->logFile, FILE_IGNORE_NEW_LINES), fn ($l) => str_contains($l, 'forged') && !preg_match('/^\[\d{4}-/', $l)));
    }

    public function testTextWithoutControlCharactersIsLoggedUnchanged(): void
    {
        Log::info('Facture pour Élodie Müller, 山田太郎, 🎉 café, 12 €');

        $this->assertStringContainsString('Facture pour Élodie Müller, 山田太郎, 🎉 café, 12 €', $this->logContents());
    }
}
