<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\LocalServers;
use Tests\TestCase;

/**
 * Size and format checks on every `ftp.*` request field.
 *
 * A request that must be refused points at the fake FTP server with otherwise valid credentials,
 * so a missing check shows up as FTP commands in the server transcript.
 */
class FtpFieldLimitsTest extends TestCase
{
    use LocalServers;

    private static string $workDir;
    private static string $ftpDir;
    private static string $commandLog;
    private static int $ftpPort;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        self::$workDir = sys_get_temp_dir() . '/ias-ftp-limits-test-' . getmypid();
        self::$ftpDir = self::$workDir . '/ftp';
        self::$commandLog = self::$workDir . '/commands.log';
        mkdir(self::$ftpDir, 0777, true);

        self::$ftpPort = self::freePort();
        self::startProcess(
            [PHP_BINARY, __DIR__ . '/../Support/fake-ftp-server.php', (string) self::$ftpPort, self::$ftpDir],
            ['COMMAND_LOG' => self::$commandLog],
        );
        self::waitForPort(self::$ftpPort);
    }

    public static function tearDownAfterClass(): void
    {
        self::stopProcesses();
        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        parent::setUp();
        foreach (glob(self::$ftpDir . '/*') as $file) {
            unlink($file);
        }
        file_put_contents(self::$commandLog, '');
    }

    private function ftp(array $override = []): array
    {
        return array_replace([
            'host' => '127.0.0.1',
            'port' => self::$ftpPort,
            'username' => 'user',
            'password' => 'pass',
            'path' => self::$ftpDir,
        ], $override);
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

    private function receivedCommands(): string
    {
        return file_get_contents(self::$commandLog);
    }

    /** The request is refused on `$key` and no FTP command reached the server. */
    private function assertRefused(array $ftp, string $key): void
    {
        $response = $this->postJson('/api/invoice/generate', $this->payload(['ftp' => $ftp]));

        $response->assertStatus(422);
        // The validator answers with the error bag itself, keyed by the dotted field name.
        $this->assertArrayHasKey($key, $response->json());
        $this->assertSame('', $this->receivedCommands(), 'A refused request must not open an FTP session');
    }

    /**
     * The field passes validation. A bad `lang` makes the request fail on that key alone, so the
     * check never opens a connection (the host would not resolve for most values).
     */
    private function assertFieldAccepted(array $ftp, string $key): void
    {
        $response = $this->postJson('/api/invoice/generate', $this->payload(['lang' => 'xx', 'ftp' => $ftp]));

        $response->assertStatus(422);
        $this->assertArrayHasKey('lang', $response->json());
        $this->assertArrayNotHasKey($key, $response->json(), "{$key} should be accepted");
        $this->assertSame('', $this->receivedCommands());
    }

    public static function limitsProvider(): array
    {
        $dnsLabels = static fn (int $length): string => substr(str_repeat('a.', (int) ceil($length / 2)), 0, $length);

        return [
            'host at 253' => ['host', $dnsLabels(253), true],
            'host at 254' => ['host', $dnsLabels(254), false],
            'username at 255' => ['username', str_repeat('u', 255), true],
            'username at 256' => ['username', str_repeat('u', 256), false],
            'password at 1024' => ['password', str_repeat('p', 1024), true],
            'password at 1025' => ['password', str_repeat('p', 1025), false],
            'path at 4096' => ['path', '/' . str_repeat('d', 4095), true],
            'path at 4097' => ['path', '/' . str_repeat('d', 4096), false],
            'port 1' => ['port', 1, true],
            'port 65535' => ['port', 65535, true],
            'port 0' => ['port', 0, false],
            'port -1' => ['port', -1, false],
            'port 65536' => ['port', 65536, false],
            'port as numeric string' => ['port', '21', true],
            'port as whole float' => ['port', 1e3, true],
            'port as decimal string' => ['port', '21.5', false],
            'port as fraction' => ['port', 21.5, false],
            'port as text' => ['port', 'abc', false],
            'port as array' => ['port', [21], false],
        ];
    }

    #[DataProvider('limitsProvider')]
    public function testFieldLimit(string $field, mixed $value, bool $accepted): void
    {
        $ftp = $this->ftp([$field => $value]);

        $accepted
            ? $this->assertFieldAccepted($ftp, "ftp.{$field}")
            : $this->assertRefused($ftp, "ftp.{$field}");
    }

    public static function controlCharacterProvider(): array
    {
        $cases = [];
        $bytes = ['CR' => "\r", 'LF' => "\n", 'NUL' => "\0", 'TAB' => "\t"];
        foreach (['host' => $bytes + ['space' => ' ', 'DEL' => "\x7f"], 'username' => $bytes + ['DEL' => "\x7f"], 'path' => $bytes + ['DEL' => "\x7f"], 'password' => ['CR' => "\r", 'LF' => "\n", 'NUL' => "\0"]] as $field => $set) {
            foreach ($set as $name => $char) {
                $cases["{$field} with {$name}"] = [$field, "ab{$char}cd"];
            }
        }

        // Each payload would add a command to the FTP session if it reached the wire.
        $cases['password command injection'] = ['password', "pass\r\nDELE x"];
        $cases['password bare LF injection'] = ['password', "pass\nDELE x"];
        $cases['username command injection'] = ['username', "user\r\nDELE x"];
        $cases['path command injection'] = ['path', "/tmp\r\nDELE x"];
        $cases['host command injection'] = ['host', "127.0.0.1\r\nDELE x"];

        return $cases;
    }

    #[DataProvider('controlCharacterProvider')]
    public function testControlCharactersAreRefused(string $field, string $value): void
    {
        $this->assertRefused($this->ftp([$field => $value]), "ftp.{$field}");
    }

    public static function allowedCharacterProvider(): array
    {
        return [
            'password with space and tab' => ['password', "with space\tand tab"],
            'password with unicode' => ['password', 'pässwörd-日本語'],
            'username with space' => ['username', 'john doe'],
            'username with email form' => ['username', 'john@example.com'],
            'path with space' => ['path', '/home/john/my invoices'],
            'host as ipv6 literal' => ['host', '::1'],
            'host as idn' => ['host', 'bücher.example'],
        ];
    }

    #[DataProvider('allowedCharacterProvider')]
    public function testOrdinaryCharactersAreAccepted(string $field, string $value): void
    {
        $this->assertFieldAccepted($this->ftp([$field => $value]), "ftp.{$field}");
    }

    public static function nonStringProvider(): array
    {
        $cases = [];
        foreach (['host', 'username', 'password', 'path'] as $field) {
            foreach (['array' => ['a'], 'int' => 12, 'bool' => true, 'float' => 1.5, 'object' => ['a' => 'b']] as $type => $value) {
                $cases["{$field} as {$type}"] = [$field, $value];
            }
        }

        return $cases;
    }

    #[DataProvider('nonStringProvider')]
    public function testStringFieldsRefuseOtherTypes(string $field, mixed $value): void
    {
        $this->assertRefused($this->ftp([$field => $value]), "ftp.{$field}");
    }

    public static function nullAndEmptyProvider(): array
    {
        return [
            'username null' => ['username', null],
            'username empty' => ['username', ''],
            'password null' => ['password', null],
            'password empty' => ['password', ''],
            'path null' => ['path', null],
            'path empty' => ['path', ''],
        ];
    }

    #[DataProvider('nullAndEmptyProvider')]
    public function testCredentialsAndPathAreRequiredWithHost(string $field, mixed $value): void
    {
        $this->assertRefused($this->ftp([$field => $value]), "ftp.{$field}");
    }

    public function testEmptyAndNullHostMeansNoFtpUpload(): void
    {
        foreach ([null, ''] as $host) {
            $this->postJson('/api/invoice/generate', $this->payload(['ftp' => $this->ftp(['host' => $host])]))
                ->assertStatus(201)
                ->assertHeader('Content-Type', 'application/pdf');
        }
        $this->assertSame('', $this->receivedCommands());
    }

    public static function booleanProvider(): array
    {
        return [
            'ssl "yes"' => ['ssl', 'yes', false],
            'ssl "false"' => ['ssl', 'false', false],
            'ssl 2' => ['ssl', 2, false],
            'ssl array' => ['ssl', [true], false],
            'passive "yes"' => ['passive', 'yes', false],
            'passive "false"' => ['passive', 'false', false],
            'passive 2' => ['passive', 2, false],
            'passive array' => ['passive', [true], false],
            'ssl true' => ['ssl', true, true],
            'ssl false' => ['ssl', false, true],
            'ssl 0' => ['ssl', 0, true],
            'ssl "1"' => ['ssl', '1', true],
            'ssl null' => ['ssl', null, true],
            'passive true' => ['passive', true, true],
            'passive false' => ['passive', false, true],
            'passive 1' => ['passive', 1, true],
            'passive "0"' => ['passive', '0', true],
            'passive null' => ['passive', null, true],
        ];
    }

    #[DataProvider('booleanProvider')]
    public function testBooleanFields(string $field, mixed $value, bool $accepted): void
    {
        $ftp = $this->ftp([$field => $value]);

        $accepted
            ? $this->assertFieldAccepted($ftp, "ftp.{$field}")
            : $this->assertRefused($ftp, "ftp.{$field}");
    }

    public function testFtpMustBeAnObject(): void
    {
        foreach (['text', 12, true] as $value) {
            $response = $this->postJson('/api/invoice/generate', $this->payload(['ftp' => $value]));

            $response->assertStatus(422);
            $this->assertArrayHasKey('ftp', $response->json());
        }
    }

    public function testUnknownKeysInsideFtpAreIgnored(): void
    {
        $this->assertFieldAccepted($this->ftp(['extra' => str_repeat('x', 10000)]), 'ftp.extra');
    }

    public function testValidRequestStillUploads(): void
    {
        $this->postJson('/api/invoice/generate', $this->payload(['ftp' => $this->ftp(['ssl' => false, 'passive' => true])]))
            ->assertStatus(201)
            ->assertJsonPath('ftp.uploaded', true);
        $this->assertCount(1, glob(self::$ftpDir . '/invoice_INV-42_*.pdf'));
        $this->assertStringContainsString("USER user\n", $this->receivedCommands());
    }

    public function testEnvConfiguredDestinationStillUploads(): void
    {
        config(['delivery.ftp' => [
            'host' => '127.0.0.1',
            'port' => (string) self::$ftpPort,
            'ssl' => 'false',
            'passive' => 'true',
            'username' => 'user',
            'password' => 'pass',
            'path' => self::$ftpDir,
        ]]);

        $this->postJson('/api/invoice/generate', $this->payload())
            ->assertStatus(201)
            ->assertJsonPath('ftp.uploaded', true);
        $this->assertCount(1, glob(self::$ftpDir . '/invoice_INV-42_*.pdf'));
    }

    public function testBodyPasswordOverEnvHostStillWorks(): void
    {
        config(['delivery.ftp' => [
            'host' => '127.0.0.1',
            'port' => (string) self::$ftpPort,
            'username' => 'user',
            'password' => 'wrong',
            'path' => self::$ftpDir,
        ]]);

        $this->postJson('/api/invoice/generate', $this->payload(['ftp' => ['password' => 'pass']]))
            ->assertStatus(201)
            ->assertJsonPath('ftp.uploaded', true);
    }

    public function testEnvValuesGoThroughTheSameRules(): void
    {
        config(['delivery.ftp' => [
            'host' => '127.0.0.1',
            'port' => (string) self::$ftpPort,
            'username' => 'user',
            'password' => "pass\r\nDELE x",
            'path' => self::$ftpDir,
        ]]);

        $response = $this->postJson('/api/invoice/generate', $this->payload());

        $response->assertStatus(422);
        $this->assertArrayHasKey('ftp.password', $response->json());
        $this->assertSame('', $this->receivedCommands());
    }
}
