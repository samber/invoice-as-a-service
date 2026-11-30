<?php

namespace Tests\Feature;

use App\Helpers\Storage;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\RequestOptions;
use ReflectionClass;
use Tests\Support\LocalServers;
use Tests\TestCase;

/**
 * The Zapier request is multipart only. Guzzle ignores unknown option keys without a word, so a
 * misspelled key is dead code that looks like behavior; its valid spelling (`json`) would replace
 * the multipart body instead of adding to it.
 */
class ZapierRequestOptionsTest extends TestCase
{
    use LocalServers;

    private const PDF = "%PDF-1.4 fake document\n";
    private const FILE_NAME = 'invoice-42.pdf';
    private const REQUEST = ['id' => 'INV-1', 'currency' => 'EUR'];
    // Not valid UTF-8: Guzzle's `json` option cannot encode it.
    private const BINARY_PDF = "%PDF-1.4\n\xB5\xF1\xFF binary\n";

    private static string $captureFile;
    private static string $baseUrl;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        self::$captureFile = sys_get_temp_dir() . '/ias-zapier-options-test-' . getmypid() . '-requests.jsonl';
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

    /** The options array handed to Guzzle, read through the private builder. */
    private function zapierOptions(string $doc = self::PDF): array
    {
        $storage = new Storage($doc);
        $method = (new ReflectionClass($storage))->getMethod('zapierRequestOptions');

        return $method->invoke($storage, self::FILE_NAME, json_encode(self::REQUEST));
    }

    /** Names of every option Guzzle documents, taken from its own constants. */
    private static function guzzleOptionNames(): array
    {
        return array_values((new ReflectionClass(RequestOptions::class))->getConstants());
    }

    /** Keys that are not Guzzle options or that carry surrounding whitespace. */
    private static function invalidKeys(array $options): array
    {
        return array_values(array_filter(
            array_keys($options),
            fn ($key) => !in_array($key, self::guzzleOptionNames(), true) || $key !== trim((string) $key),
        ));
    }

    /** Sends the options through a real Guzzle client with a mock handler and returns the sent request. */
    private function sendThroughGuzzle(array $options)
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler([new Response(200)]));
        $stack->push(Middleware::history($history));

        (new Client(['handler' => $stack]))->request('POST', 'https://hooks.zapier.com/hooks/catch/1/2', $options);

        $this->assertCount(1, $history);

        return $history[0]['request'];
    }

    // --- option keys ---------------------------------------------------------

    public function testEveryOptionKeyIsAGuzzleOption(): void
    {
        $this->assertSame([], self::invalidKeys($this->zapierOptions()));
    }

    public function testOptionKeysCarryNoSurroundingWhitespace(): void
    {
        foreach (array_keys($this->zapierOptions()) as $key) {
            $this->assertSame(trim($key), $key, "Option key '{$key}' has surrounding whitespace");
        }
    }

    public function testKeyCheckCatchesWhitespaceAndUnknownKeys(): void
    {
        // Positive controls: the check must be able to fail.
        $this->assertSame([' json'], self::invalidKeys(['multipart' => [], ' json' => []]));
        $this->assertSame(['json '], self::invalidKeys(['multipart' => [], 'json ' => []]));
        $this->assertSame(['jsno'], self::invalidKeys(['multipart' => [], 'jsno' => []]));
        $this->assertSame([], self::invalidKeys(['multipart' => [], 'timeout' => 30]));
    }

    public function testOptionsAreMultipartTimeoutAndNoRedirects(): void
    {
        $options = $this->zapierOptions();

        $this->assertEqualsCanonicalizing(['multipart', 'timeout', 'allow_redirects'], array_keys($options));
        $this->assertSame(30, $options['timeout']);
        $this->assertFalse($options['allow_redirects']);
    }

    // --- multipart parts -----------------------------------------------------

    public function testMultipartPartsAreUnchanged(): void
    {
        $this->assertSame([
            ['name' => 'file', 'contents' => self::PDF, 'filename' => self::FILE_NAME],
            ['name' => 'filename', 'contents' => self::FILE_NAME],
            ['name' => 'extension', 'contents' => 'pdf'],
            ['name' => 'request', 'contents' => json_encode(self::REQUEST)],
        ], $this->zapierOptions()['multipart']);
    }

    public function testRequestSentByGuzzleIsMultipartWithEveryPart(): void
    {
        $request = $this->sendThroughGuzzle($this->zapierOptions());
        $body = (string) $request->getBody();

        $this->assertStringStartsWith('multipart/form-data; boundary=', $request->getHeaderLine('Content-Type'));
        $this->assertStringContainsString('name="file"; filename="' . self::FILE_NAME . '"', $body);
        $this->assertStringContainsString(self::PDF, $body);
        $this->assertStringContainsString('name="filename"', $body);
        $this->assertStringContainsString('name="extension"', $body);
        $this->assertStringContainsString('name="request"', $body);
        $this->assertStringContainsString(json_encode(self::REQUEST), $body);
    }

    public function testRequestReachingTheHookCarriesTheSameParts(): void
    {
        $result = (new Storage(self::PDF))->uploadZapier(['zap_url' => self::$baseUrl . '/status/200', 'filename' => self::FILE_NAME], 'default.pdf', self::REQUEST);

        $this->assertTrue($result['uploaded']);

        $lines = array_values(array_filter(explode("\n", file_get_contents(self::$captureFile))));
        $this->assertCount(1, $lines);
        $captured = json_decode($lines[0], true);

        $this->assertSame('POST', $captured['method']);
        $this->assertStringStartsWith('multipart/form-data', $captured['headers']['Content-Type']);
        $this->assertSame([
            'filename' => self::FILE_NAME,
            'extension' => 'pdf',
            'request' => json_encode(self::REQUEST),
        ], $captured['fields']);
        $this->assertSame(['file' => ['name' => self::FILE_NAME, 'content' => self::PDF]], $captured['files']);
    }

    // --- why the misspelled key cannot simply be renamed ---------------------

    public function testRenamingTheDeadKeyToJsonReplacesTheMultipartBody(): void
    {
        $options = $this->zapierOptions();
        $options['json'] = [['request' => self::REQUEST, 'file' => self::PDF, 'filename' => self::FILE_NAME]];

        $request = $this->sendThroughGuzzle($options);

        // The multipart request no longer exists: the hook would receive JSON instead of the file part.
        $this->assertSame('application/json', $request->getHeaderLine('Content-Type'));
        $this->assertStringNotContainsString('multipart', $request->getHeaderLine('Content-Type'));
        $this->assertStringNotContainsString('name="file"', (string) $request->getBody());
    }

    public function testRenamingTheDeadKeyToJsonBreaksTheRequestOfARealPdf(): void
    {
        $options = $this->zapierOptions(self::BINARY_PDF);
        $options['json'] = [['request' => self::REQUEST, 'file' => self::BINARY_PDF, 'filename' => self::FILE_NAME]];

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/json_encode error/');
        $this->sendThroughGuzzle($options);
    }

    public function testRequestOfARealPdfStillSucceeds(): void
    {
        $request = $this->sendThroughGuzzle($this->zapierOptions(self::BINARY_PDF));

        $this->assertStringContainsString(self::BINARY_PDF, (string) $request->getBody());
    }
}
