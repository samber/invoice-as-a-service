<?php

namespace Tests\Feature;

use App\Helpers\Storage;
use Illuminate\Validation\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\LocalServers;
use Tests\TestCase;

/**
 * Webhook destinations: a URL supplied in the request body must be https, a URL from the
 * instance configuration (DELIVERY_WEBHOOK_URL) is not restricted, and nothing the remote
 * server answers is relayed to the API caller.
 */
class WebhookHardeningTest extends TestCase
{
    use LocalServers;

    private const PDF = "%PDF-1.4 fake document\n";
    private const BODY_MARKER = 'SECRET-BODY-MARKER';
    private const HEADER_MARKER = 'HEADER-MARKER';

    private static string $captureFile;
    private static string $baseUrl;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        self::$captureFile = sys_get_temp_dir() . '/ias-webhook-test-' . getmypid() . '-requests.jsonl';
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

    // --- scheme of a body-supplied url --------------------------------------

    #[DataProvider('rejectedSchemeProvider')]
    public function testBodyWebhookUrlMustBeHttps(string $url): void
    {
        $this->postJson('/api/invoice/generate', $this->payload(['webhook' => ['url' => $url]]))
            ->assertStatus(422)
            ->assertJsonStructure(['webhook.url']);

        $this->assertSame([], $this->captured());
    }

    public static function rejectedSchemeProvider(): array
    {
        return [
            'http' => ['http://hook.example.com/store'],
            'http upper case' => ['HTTP://hook.example.com/store'],
            'ftp' => ['ftp://hook.example.com/store'],
            'file' => ['file:///etc/passwd'],
            'javascript' => ['javascript:alert(1)'],
            'gopher' => ['gopher://hook.example.com/_x'],
            'scheme-less host' => ['hook.example.com/store'],
            'scheme-less with port' => ['hook.example.com:8080/store'],
            'protocol-relative' => ['//hook.example.com/store'],
            'leading space' => [' http://hook.example.com/store'],
            'https lookalike scheme' => ['httpsx://hook.example.com/store'],
            'https in the path only' => ['http://hook.example.com/https://x'],
        ];
    }

    #[DataProvider('nonStringProvider')]
    public function testBodyWebhookUrlOfAnotherTypeIsRejected(mixed $value): void
    {
        $this->postJson('/api/invoice/generate', $this->payload(['webhook' => ['url' => $value]]))
            ->assertStatus(422)
            ->assertJsonStructure(['webhook.url']);
    }

    public static function nonStringProvider(): array
    {
        return ['integer' => [42], 'true' => [true], 'array' => [['https://hook.example.com']]];
    }

    #[DataProvider('acceptedSchemeProvider')]
    public function testBodyWebhookHttpsUrlPassesValidation(string $url): void
    {
        // Port 1 is closed: the request is accepted, then delivery fails and is reported as such.
        $response = $this->postJson('/api/invoice/generate', $this->payload(['webhook' => ['url' => $url]]));

        $response->assertStatus(502)->assertJsonPath('webhook.uploaded', false);
    }

    public static function acceptedSchemeProvider(): array
    {
        return [
            'https' => ['https://localhost:1/store'],
            'https upper case scheme' => ['HTTPS://localhost:1/store'],
            'https mixed case scheme' => ['HttpS://localhost:1/store'],
        ];
    }

    public function testBodyWebhookUrlStillNeedsAResolvableHost(): void
    {
        Validator::fakeDnsLookups(false);

        $this->postJson('/api/invoice/generate', $this->payload(['webhook' => ['url' => 'https://no-such-host.invalid/store']]))
            ->assertStatus(422)
            ->assertJsonStructure(['webhook.url']);
    }

    public function testBodyWebhookUrlOnlyEnforcesHttpsWhenBodySuppliesIt(): void
    {
        // Positive control: the same http URL passes when it comes from the instance configuration.
        config(['delivery.webhook' => ['url' => $this->localhostUrl('/env-hook'), 'headers' => null]]);

        $this->postJson('/api/invoice/generate', $this->payload())
            ->assertStatus(201)
            ->assertJsonPath('webhook.uploaded', true);

        $this->assertSame('/env-hook', $this->captured()[0]['path']);
    }

    public function testEnvHttpWebhookStillReceivesHeadersAndDeliversWhenBodyOnlySetsHeaders(): void
    {
        config(['delivery.webhook' => ['url' => $this->localhostUrl('/env-hook'), 'headers' => null]]);

        $this->postJson('/api/invoice/generate', $this->payload(['webhook' => ['headers' => ['x-mine' => '1']]]))
            ->assertStatus(201)
            ->assertJsonPath('webhook.uploaded', true);

        $request = $this->captured()[0];
        $this->assertSame('/env-hook', $request['path']);
        $this->assertSame('1', array_change_key_case($request['headers'])['x-mine']);
    }

    #[DataProvider('absentBodyUrlProvider')]
    public function testBodyUrlNullOrEmptyIsAbsentAndKeepsEnvHttpUrl(mixed $bodyUrl): void
    {
        config(['delivery.webhook' => ['url' => $this->localhostUrl('/env-hook'), 'headers' => null]]);

        $this->postJson('/api/invoice/generate', $this->payload(['webhook' => ['url' => $bodyUrl]]))
            ->assertStatus(201)
            ->assertJsonPath('webhook.uploaded', true);

        $this->assertSame('/env-hook', $this->captured()[0]['path']);
    }

    public static function absentBodyUrlProvider(): array
    {
        return ['null' => [null], 'empty string' => ['']];
    }

    public function testBodyHttpsUrlReplacesEnvUrlAndIsNotMixedWithIt(): void
    {
        config(['delivery.webhook' => ['url' => $this->localhostUrl('/env-hook'), 'headers' => null]]);

        $this->postJson('/api/invoice/generate', $this->payload(['webhook' => ['url' => 'http://localhost:1/body-hook']]))
            ->assertStatus(422)
            ->assertJsonStructure(['webhook.url']);

        // The env hook was not used as a fallback.
        $this->assertSame([], $this->captured());
    }

    public function testStorageDoesNotRestrictTheSchemeItIsGiven(): void
    {
        // The https rule lives in request validation, so the operator's http URL reaches Storage unchanged.
        $result = (new Storage(self::PDF))->uploadWebhook(['url' => self::$baseUrl . '/hook'], 'invoice.pdf', ['id' => 'INV-1']);

        $this->assertTrue($result['uploaded']);
    }

    // --- nothing from the remote server reaches the caller -------------------

    private function assertNoRemoteTextIn(string $content): void
    {
        $this->assertStringNotContainsString(self::BODY_MARKER, $content);
        $this->assertStringNotContainsString(self::HEADER_MARKER, $content);
        $this->assertStringNotContainsStringIgnoringCase('x-secret', $content);
        $this->assertStringNotContainsStringIgnoringCase('content-type', $content);
        $this->assertStringNotContainsString('HTTP/1.1', $content);
    }

    #[DataProvider('failureStatusProvider')]
    public function testApiResponseHoldsOnlyStatusOfARemoteFailure(int $status, string $phrase): void
    {
        config(['delivery.webhook' => ['url' => $this->localhostUrl("/leak/{$status}"), 'headers' => null]]);

        $response = $this->postJson('/api/invoice/generate', $this->payload());

        $response->assertStatus(502)
            ->assertJsonPath('webhook.uploaded', false)
            ->assertJsonPath('webhook.reason', $phrase)
            ->assertJsonPath('webhook.message', "HTTP {$status} {$phrase}");
        $this->assertNoRemoteTextIn($response->getContent());
        // The HTTP headers of our own response are ours: the remote header must not be copied there.
        $this->assertNull($response->headers->get('X-Secret'));
    }

    public static function failureStatusProvider(): array
    {
        return [
            'bad request' => [400, 'Bad Request'],
            'not found' => [404, 'Not Found'],
            'internal server error' => [500, 'Internal Server Error'],
            'bad gateway' => [502, 'Bad Gateway'],
        ];
    }

    public function testRedirectEndingInAnErrorHoldsOnlyTheFinalStatus(): void
    {
        config(['delivery.webhook' => ['url' => $this->localhostUrl('/redirect-to-leak'), 'headers' => null]]);

        $response = $this->postJson('/api/invoice/generate', $this->payload());

        $response->assertStatus(502)->assertJsonPath('webhook.message', 'HTTP 500 Internal Server Error');
        $this->assertNoRemoteTextIn($response->getContent());
    }

    public function testRedirectLoopHoldsNoRemoteHeaderOrBody(): void
    {
        config(['delivery.webhook' => ['url' => $this->localhostUrl('/redirect-loop'), 'headers' => null]]);

        $response = $this->postJson('/api/invoice/generate', $this->payload());

        $response->assertStatus(502)->assertJsonPath('webhook.uploaded', false);
        $this->assertNoRemoteTextIn($response->getContent());
        // The exception text names the final URL: the message is the generic status text.
        $this->assertStringNotContainsString('redirect-loop', (string) $response->json('webhook.message'));
    }

    public function testRedirectWithoutLocationIsNotAnErrorAndRelaysNothing(): void
    {
        config(['delivery.webhook' => ['url' => $this->localhostUrl('/redirect-no-location'), 'headers' => null]]);

        $response = $this->postJson('/api/invoice/generate', $this->payload());

        $response->assertStatus(201)->assertJsonPath('webhook.uploaded', true);
        $this->assertNoRemoteTextIn($response->getContent());
        $this->assertSame(['uploaded', 'path', 'method'], array_keys($response->json('webhook')));
    }

    public function testSuccessResponseRelaysNoRemoteBodyOrHeader(): void
    {
        $result = (new Storage(self::PDF))->uploadWebhook(['url' => self::$baseUrl . '/status/200'], 'invoice.pdf', ['id' => 'INV-1']);

        $this->assertSame(['uploaded' => true, 'path' => self::$baseUrl . '/status/200', 'method' => 'POST'], $result);
        // The stand-in answers "status 200": that text is not part of the result.
        $this->assertStringNotContainsString('status 200', json_encode($result));
    }

    public function testStorageFailureResultHasOnlyTheKnownFields(): void
    {
        $result = (new Storage(self::PDF))->uploadWebhook(['url' => self::$baseUrl . '/leak/500'], 'invoice.pdf', ['id' => 'INV-1']);

        $this->assertSame(['uploaded', 'reason', 'message'], array_keys($result));
        $this->assertSame('HTTP 500 Internal Server Error', $result['message']);
        $this->assertNoRemoteTextIn(json_encode($result));
    }

    public function testConnectionRefusedMessageNamesNeitherHostNorPort(): void
    {
        config(['delivery.webhook' => ['url' => 'http://localhost:1/hook', 'headers' => null]]);

        $response = $this->postJson('/api/invoice/generate', $this->payload());

        $response->assertStatus(502)->assertJsonPath('webhook.uploaded', false);
        $message = (string) $response->json('webhook.message');
        $reason = (string) $response->json('webhook.reason');
        $this->assertNotSame('', $message);
        foreach ([$message, $reason] as $text) {
            $this->assertStringNotContainsString('localhost', $text);
            $this->assertStringNotContainsString('127.0.0.1', $text);
            $this->assertStringNotContainsString(':1', $text);
            $this->assertStringNotContainsStringIgnoringCase('cURL', $text);
        }
    }

    public function testConnectionFailureKeepsTheResponseFieldNames(): void
    {
        $result = (new Storage(self::PDF))->uploadWebhook(['url' => 'http://localhost:1/hook'], 'invoice.pdf', ['id' => 'INV-1']);

        $this->assertSame(['uploaded', 'reason', 'message'], array_keys($result));
        $this->assertFalse($result['uploaded']);
    }
}
