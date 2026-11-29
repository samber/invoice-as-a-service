<?php

namespace Tests\Feature;

use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * API_TOKEN (config services.api.token) makes the api group require `Authorization: Bearer <token>`.
 * Unset or blank keeps the API open.
 */
class ApiTokenTest extends TestCase
{
    private const ENDPOINT = '/api/invoice/generate';

    private const TOKEN = 'k3y-For-Tests_0123456789';

    // Name of the throttle bucket of an anonymous client: the api group applies `throttle:120,1`.
    private const ANONYMOUS_RATE_LIMIT_SEED = '|';

    // Default REMOTE_ADDR of Laravel test requests.
    private const TEST_CLIENT_IP = '127.0.0.1';

    /** @var list<string> message and context of every log line written during the test */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();
        // The rate limiter counts in the default cache store, a shared file store otherwise
        // (config/cache.php reads CACHE_DRIVER, not the CACHE_STORE of phpunit.xml).
        config(['cache.default' => 'array']);
        Event::listen(MessageLogged::class, function (MessageLogged $event): void {
            $this->logged[] = $event->message . ' ' . json_encode($event->context);
        });
    }

    protected function tearDown(): void
    {
        $this->setEnv(null);
        parent::tearDown();
    }

    private function setEnv(?string $value): void
    {
        if ($value === null) {
            putenv('API_TOKEN');
            unset($_ENV['API_TOKEN'], $_SERVER['API_TOKEN']);

            return;
        }

        putenv('API_TOKEN=' . $value);
        $_ENV['API_TOKEN'] = $value;
        $_SERVER['API_TOKEN'] = $value;
    }

    private function setToken(?string $token): void
    {
        config(['services.api.token' => $token]);
    }

    private function payload(): array
    {
        return [
            'id' => 'INV-1',
            'currency' => 'EUR',
            'lang' => 'en',
            'date' => 1700000000,
            'due_date' => 1702592000,
            'items' => [['title' => 'Consulting', 'price' => 100, 'quantity' => 2, 'tax' => 20]],
            'customer' => ['summary' => 'Customer Inc', 'address_line_1' => '1 Customer street'],
            'company' => ['summary' => 'Company Inc', 'address_line_1' => '1 Company street'],
        ];
    }

    private function generate(?string $authorization = null, string $uri = self::ENDPOINT, array $extra = []): TestResponse
    {
        $headers = $authorization === null ? [] : ['Authorization' => $authorization];

        return $this->postJson($uri, $this->payload() + $extra, $headers);
    }

    private function assertUnauthorized(TestResponse $response, string ...$secrets): void
    {
        $response->assertStatus(401)
            ->assertHeader('WWW-Authenticate', 'Bearer')
            ->assertExactJson(['message' => 'Unauthenticated.']);

        foreach ([self::TOKEN, ...$secrets] as $secret) {
            $this->assertStringNotContainsString($secret, $response->getContent());
            foreach ($response->headers->all() as $name => $values) {
                $this->assertStringNotContainsString($secret, implode(' ', $values), "header $name");
            }
            foreach ($this->logged as $line) {
                $this->assertStringNotContainsString($secret, $line);
            }
        }
    }

    private function assertGenerated(TestResponse $response): void
    {
        $response->assertStatus(201);
        $this->assertStringStartsWith('%PDF-', $response->getContent());
    }

    public function testUnsetTokenKeepsTheApiOpen(): void
    {
        $this->setToken(null);

        $this->assertGenerated($this->generate());
    }

    #[DataProvider('blankProvider')]
    public function testBlankTokenKeepsTheApiOpen(string $blank): void
    {
        $this->setToken($blank);

        $this->assertGenerated($this->generate());
        $this->assertGenerated($this->generate('Bearer anything'));
    }

    public static function blankProvider(): array
    {
        return ['empty' => [''], 'spaces' => ['   '], 'tabs and newlines' => ["\t\n "]];
    }

    public function testMissingHeaderIsRejected(): void
    {
        $this->setToken(self::TOKEN);

        $this->assertUnauthorized($this->generate());
    }

    public function testCorrectTokenPasses(): void
    {
        $this->setToken(self::TOKEN);

        $this->assertGenerated($this->generate('Bearer ' . self::TOKEN));
    }

    #[DataProvider('schemeCaseProvider')]
    public function testSchemeIsCaseInsensitive(string $scheme): void
    {
        $this->setToken(self::TOKEN);

        $this->assertGenerated($this->generate($scheme . ' ' . self::TOKEN));
    }

    public static function schemeCaseProvider(): array
    {
        return [['bearer'], ['BEARER'], ['BeArEr']];
    }

    public function testExtraSpacesAroundTheTokenAreIgnored(): void
    {
        $this->setToken(self::TOKEN);

        $this->assertGenerated($this->generate('  Bearer    ' . self::TOKEN . '   '));
        $this->assertGenerated($this->generate("Bearer\t" . self::TOKEN));
    }

    public function testSurroundingWhitespaceInConfiguredTokenIsTrimmed(): void
    {
        $this->setToken("  \t" . self::TOKEN . " \n");

        $this->assertGenerated($this->generate('Bearer ' . self::TOKEN));
    }

    public function testEnvironmentVariableFeedsTheConfig(): void
    {
        $this->setEnv(' ' . self::TOKEN . ' ');
        $this->refreshApplication();
        config(['cache.default' => 'array']);

        $this->assertUnauthorized($this->generate());
        $this->assertGenerated($this->generate('Bearer ' . self::TOKEN));
    }

    public function testUnsetEnvironmentVariableKeepsTheApiOpen(): void
    {
        $this->setEnv(null);
        $this->refreshApplication();
        config(['cache.default' => 'array']);

        $this->assertNull(config('services.api.token'));
        $this->assertGenerated($this->generate());
    }

    #[DataProvider('wrongTokenProvider')]
    public function testWrongTokenIsRejected(string $given): void
    {
        $this->setToken(self::TOKEN);

        $this->assertUnauthorized($this->generate('Bearer ' . $given), $given);
    }

    public static function wrongTokenProvider(): array
    {
        return [
            'different' => ['wrong-token-value-xyz'],
            'prefix of the token' => [substr(self::TOKEN, 0, 10)],
            'token plus a suffix' => [self::TOKEN . 'x'],
            'other case' => [strtoupper(self::TOKEN)],
            'very long' => [str_repeat('a', 16384)],
            'one character' => ['k'],
        ];
    }

    public function testNumericLookingTokensAreComparedAsStrings(): void
    {
        // "0e123" == "0e456" is true in PHP: both read as the float 0.
        $this->setToken('0e123');

        $this->assertUnauthorized($this->generate('Bearer 0e456'), '0e123', '0e456');
        $this->assertGenerated($this->generate('Bearer 0e123'));
    }

    #[DataProvider('malformedHeaderProvider')]
    public function testMalformedHeaderIsRejected(string $header): void
    {
        $this->setToken(self::TOKEN);

        $this->assertUnauthorized($this->generate($header));
    }

    public static function malformedHeaderProvider(): array
    {
        return [
            'basic scheme' => ['Basic ' . self::TOKEN],
            'basic with base64' => ['Basic ' . base64_encode('user:' . self::TOKEN)],
            'bearer after another scheme' => ['Basic Bearer ' . self::TOKEN],
            'no scheme' => [self::TOKEN],
            'scheme only' => ['Bearer'],
            'scheme and spaces' => ['Bearer    '],
            'no space after scheme' => ['Bearer' . self::TOKEN],
            'empty' => [''],
        ];
    }

    public function testVeryLongHeaderIsRejected(): void
    {
        $this->setToken(self::TOKEN);

        $this->assertUnauthorized($this->generate('Bearer ' . str_repeat(self::TOKEN, 1000)));
    }

    public function testTokenInQueryStringIsRejected(): void
    {
        $this->setToken(self::TOKEN);

        foreach (['token', 'api_token', 'access_token'] as $name) {
            $this->assertUnauthorized($this->generate(null, self::ENDPOINT . '?' . $name . '=' . self::TOKEN));
        }
    }

    public function testTokenInBodyIsRejected(): void
    {
        $this->setToken(self::TOKEN);

        $this->assertUnauthorized($this->generate(null, self::ENDPOINT, [
            'token' => self::TOKEN,
            'api_token' => self::TOKEN,
            'access_token' => self::TOKEN,
        ]));
    }

    public function testTokenInCookieIsRejected(): void
    {
        $this->setToken(self::TOKEN);

        $response = $this->withUnencryptedCookie('api_token', self::TOKEN)
            ->withUnencryptedCookie('token', self::TOKEN)
            ->postJson(self::ENDPOINT, $this->payload());

        $this->assertUnauthorized($response);
    }

    public function testRejectedRequestsCountAgainstTheRateLimit(): void
    {
        $this->setToken(self::TOKEN);

        $this->generate()->assertStatus(401);
        $this->generate('Bearer nope')->assertStatus(401);

        $this->assertSame(2, RateLimiter::attempts(sha1(self::ANONYMOUS_RATE_LIMIT_SEED . self::TEST_CLIENT_IP)));
    }

    public function testRejectedRequestDoesNotReachTheController(): void
    {
        $this->setToken(self::TOKEN);

        // An empty body fails validation with 422 once it reaches the controller.
        $this->postJson(self::ENDPOINT, [])->assertStatus(401);
        $this->postJson(self::ENDPOINT, [], ['Authorization' => 'Bearer ' . self::TOKEN])->assertStatus(422);
    }

    public function testLogsNeverContainTheTokens(): void
    {
        $this->setToken(self::TOKEN);
        $given = 'given-secret-value-42';

        // Positive control: the listener does capture log lines.
        Log::info('probe line');
        $this->assertStringContainsString('probe line', implode("\n", $this->logged));

        $this->assertUnauthorized($this->generate('Bearer ' . $given), $given);
        $this->assertGenerated($this->generate('Bearer ' . self::TOKEN));

        foreach ($this->logged as $line) {
            $this->assertStringNotContainsString(self::TOKEN, $line);
            $this->assertStringNotContainsString($given, $line);
        }
    }

    public function testWebRootIsNotBehindTheToken(): void
    {
        $this->setToken(self::TOKEN);

        $this->get('/')->assertRedirect('https://github.com/samber/invoice-as-a-service');
    }

    public function testCorsPreflightDoesNotNeedTheToken(): void
    {
        $this->setToken(self::TOKEN);

        // Browsers send the preflight without the Authorization header: it must not get a 401.
        $preflight = $this->call('OPTIONS', self::ENDPOINT, [], [], [], [
            'HTTP_ORIGIN' => 'https://example.com',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
            'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'authorization,content-type',
        ]);

        $this->assertNotSame(401, $preflight->getStatusCode());
        $this->assertTrue($preflight->isSuccessful(), 'preflight status ' . $preflight->getStatusCode());
        $preflight->assertHeader('Access-Control-Allow-Origin', '*');
        $this->assertStringContainsString('POST', strtoupper((string) $preflight->headers->get('Access-Control-Allow-Methods')));
        $this->assertStringContainsString('authorization', strtolower((string) $preflight->headers->get('Access-Control-Allow-Headers')));
    }

    public function testUnauthorizedResponseCarriesCorsHeaders(): void
    {
        $this->setToken(self::TOKEN);

        // Without Access-Control-Allow-Origin, a browser frontend could not read the 401.
        $response = $this->postJson(self::ENDPOINT, $this->payload(), ['Origin' => 'https://example.com']);

        $this->assertUnauthorized($response);
        $response->assertHeader('Access-Control-Allow-Origin', '*');
    }
}
