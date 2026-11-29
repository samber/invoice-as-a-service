<?php

namespace Tests\Feature;

use App\Helpers\Storage;
use Tests\Support\LocalServers;
use Tests\TestCase;

/**
 * `webhook.headers` is optional: a webhook configured without headers must still be delivered.
 */
class StorageWebhookHeadersTest extends TestCase
{
    use LocalServers;

    private static string $workDir;
    private static string $captureFile;
    private static string $baseUrl;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        self::$workDir = sys_get_temp_dir() . '/ias-webhook-headers-test-' . getmypid();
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
        file_put_contents(self::$captureFile, '');
    }

    public function testWebhookWithoutHeadersKeyIsDelivered(): void
    {
        $result = (new Storage("%PDF-1.4 fake\n"))->uploadWebhook(['url' => self::$baseUrl . '/hook'], 'invoice.pdf', ['id' => 'INV-1']);

        $this->assertTrue($result['uploaded']);
    }
}
