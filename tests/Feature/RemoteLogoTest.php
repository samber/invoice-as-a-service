<?php

namespace Tests\Feature;

use App\Helpers\LogoNotFetched;
use App\Helpers\PDF;
use App\Helpers\PublicHost;
use App\Helpers\RemoteLogo;
use App\Rules\PublicHttpUrl;
use GuzzleHttp\Client;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakeHostResolver;
use Tests\Support\LocalServers;
use Tests\Support\LogoFixtures;
use Tests\TestCase;

/**
 * company.logo_url is downloaded by the service before the render, checked, and handed to Dompdf
 * as a data: URI. The stand-in logo host listens on 127.0.0.1, which PublicHost refuses: tests that
 * must reach it bind a PublicHost that trusts that one address, and name it "logo.example".
 */
class RemoteLogoTest extends TestCase
{
    use LocalServers;

    private const ENDPOINT = '/api/invoice/generate';
    private const HOST = 'logo.example';
    private const LOOPBACK = '127.0.0.1';

    // Short enough to keep the slow-server test quick, long enough for a local render.
    private const TEST_TIMEOUT_SECONDS = 2;

    private static string $captureFile;
    private static string $fixtureDir;
    private static int $port;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        $base = sys_get_temp_dir() . '/ias-logo-test-' . getmypid();
        self::$captureFile = $base . '-requests.log';
        self::$fixtureDir = $base . '-fixtures';
        @mkdir(self::$fixtureDir);

        $fixtures = [
            'ok.png' => LogoFixtures::png(3, 5),
            'other.png' => LogoFixtures::png(7, 11),
            'ok.jpg' => LogoFixtures::gd('jpeg'),
            'ok.gif' => LogoFixtures::gd('gif'),
            'ok.bmp' => LogoFixtures::gd('bmp'),
            'image.svg' => LogoFixtures::svg(),
            'page.html' => LogoFixtures::html(),
            'png-then-svg.png' => LogoFixtures::png(3, 5) . LogoFixtures::svg(),
            'svg-then-png.svg' => LogoFixtures::svg() . LogoFixtures::png(3, 5),
            'empty.png' => '',
            'at-max-px.png' => LogoFixtures::png(2000, 2000),
            'wide.png' => LogoFixtures::png(2001, 2000),
            'tall.png' => LogoFixtures::png(2000, 2001),
            'at-max-bytes.png' => LogoFixtures::png(1, 1, RemoteLogo::MAX_BYTES),
            'over-max-bytes.png' => LogoFixtures::png(1, 1, RemoteLogo::MAX_BYTES + 1),
            'truncated.png' => substr(LogoFixtures::png(300, 300), 0, 60),
        ];
        foreach ($fixtures as $name => $bytes) {
            file_put_contents(self::$fixtureDir . '/' . $name, $bytes);
        }

        self::$port = self::freePort();
        self::startProcess(
            [PHP_BINARY, '-S', self::LOOPBACK . ':' . self::$port, dirname(__DIR__) . '/Support/logo-server.php'],
            ['CAPTURE_FILE' => self::$captureFile, 'FIXTURE_DIR' => self::$fixtureDir],
        );
        self::waitForPort(self::$port);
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
        // The validation rule only sees made-up public addresses; the fetch decides on its own lookup.
        PublicHttpUrl::resolveUsing(fn (string $host) => ['93.184.216.34']);
        $this->guard([self::HOST => [self::LOOPBACK]], [self::LOOPBACK]);
        $this->app->instance(RemoteLogo::class, new RemoteLogo(self::TEST_TIMEOUT_SECONDS));
    }

    protected function tearDown(): void
    {
        PublicHttpUrl::resolveUsing(null);
        parent::tearDown();
    }

    private function guard(array $answers, array $trusted = []): void
    {
        $this->app->instance(PublicHost::class, new PublicHost(new FakeHostResolver($answers), $trusted));
    }

    private static function url(string $path, string $host = self::HOST): string
    {
        return "http://{$host}:" . self::$port . $path;
    }

    /**
     * Waits until the single-threaded server has finished a request the client abandoned (a sleep),
     * so it neither delays nor shows up in the next test.
     */
    private function waitForServerIdle(): void
    {
        (new Client(['http_errors' => false, 'timeout' => 30]))->get('http://' . self::LOOPBACK . ':' . self::$port . '/idle');
    }

    /** @return string[] paths the logo host received */
    private function captured(): array
    {
        return array_values(array_filter(explode("\n", file_get_contents(self::$captureFile))));
    }

    private function payload(array $company): array
    {
        return [
            'id' => 'INV-1',
            'currency' => 'EUR',
            'lang' => 'en',
            'date' => 1700000000,
            'due_date' => 1702592000,
            'items' => [['title' => 'Consulting', 'price' => 100, 'quantity' => 2, 'tax' => 20]],
            'customer' => ['summary' => 'Customer Inc', 'address_line_1' => '1 Customer street'],
            'company' => ['summary' => 'Company Inc', 'address_line_1' => '1 Company street'] + $company,
        ];
    }

    private function generate(array $company): TestResponse
    {
        return $this->postJson(self::ENDPOINT, $this->payload($company));
    }

    private function reason(string $url): string
    {
        try {
            app(RemoteLogo::class)->fetchAsDataUri($url);
        } catch (LogoNotFetched $e) {
            return $e->reason;
        }
        $this->fail("{$url} was accepted");
    }

    private function assertRefused(TestResponse $response): void
    {
        $response->assertStatus(422);
        $this->assertSame(['company.logo_url' => [RemoteLogo::errorMessage()]], $response->json());

        $body = $response->getContent();
        foreach ([self::HOST, self::LOOPBACK, (string) self::$port, 'svg', 'html', 'meta-data', 'missing fixture', 'not found'] as $leak) {
            $this->assertStringNotContainsStringIgnoringCase($leak, $body);
        }
    }

    /** The image XObjects of a PDF, as "width x height". */
    private static function pdfImages(string $pdf): array
    {
        preg_match_all('#/Subtype /Image\s*/Width (\d+)\s*/Height (\d+)#', $pdf, $m, PREG_SET_ORDER);

        // An image with an alpha channel also adds a soft mask of the same size: count it once.
        return array_values(array_unique(array_map(fn ($x) => "{$x[1]}x{$x[2]}", $m)));
    }

    // Accepted images

    public static function allowedImages(): array
    {
        return [
            'png' => ['ok.png', 'image/png', 'image/png'],
            'jpeg' => ['ok.jpg', 'image/jpeg', 'image/jpeg'],
            'gif' => ['ok.gif', 'image/gif', 'image/gif'],
            'bmp' => ['ok.bmp', 'image/bmp', 'image/bmp'],
            'png served as svg' => ['ok.png', 'image/svg+xml', 'image/png'],
            'png without content type' => ['ok.png', null, 'image/png'],
            'jpeg served as png' => ['ok.jpg', 'image/png', 'image/jpeg'],
        ];
    }

    #[DataProvider('allowedImages')]
    public function testDownloadsAllowedImagesAsDataUri(string $file, ?string $servedAs, string $declared): void
    {
        $path = "/file/{$file}" . ($servedAs === null ? '' : '?type=' . urlencode($servedAs));

        $uri = app(RemoteLogo::class)->fetchAsDataUri(self::url($path));

        $this->assertSame("data:{$declared};base64," . base64_encode(file_get_contents(self::$fixtureDir . "/{$file}")), $uri);
    }

    #[DataProvider('allowedImages')]
    public function testGenerateDrawsTheDownloadedLogo(string $file, ?string $servedAs, string $declared): void
    {
        $path = "/file/{$file}" . ($servedAs === null ? '' : '?type=' . urlencode($servedAs));

        $response = $this->generate(['logo_url' => self::url($path)]);

        $response->assertStatus(201)->assertHeader('Content-Type', 'application/pdf');
        $this->assertSame([parse_url($path, PHP_URL_PATH)], $this->captured());
        $this->assertNotEmpty(self::pdfImages($response->getContent()));
    }

    public function testPngWithTrailingSvgIsDeclaredAsPng(): void
    {
        // The bytes after the PNG end are never read as markup: the data URI says image/png.
        $uri = app(RemoteLogo::class)->fetchAsDataUri(self::url('/file/png-then-svg.png?type=image/svg%2Bxml'));

        $this->assertStringStartsWith('data:image/png;base64,', $uri);
    }

    public function testLogoUrlWinsOverLogoB64(): void
    {
        $response = $this->generate([
            'logo_url' => self::url('/file/ok.png'),
            'logo_b64' => 'data:image/png;base64,' . base64_encode(LogoFixtures::png(7, 11)),
        ]);

        $response->assertStatus(201);
        $this->assertSame(['3x5'], self::pdfImages($response->getContent()));
    }

    public function testLogoB64AloneIsDrawnWithoutAnyRequest(): void
    {
        $response = $this->generate(['logo_b64' => 'data:image/png;base64,' . base64_encode(LogoFixtures::png(7, 11))]);

        $response->assertStatus(201);
        $this->assertSame(['7x11'], self::pdfImages($response->getContent()));
        $this->assertSame([], $this->captured());
    }

    public function testFailingLogoUrlDoesNotFallBackToLogoB64(): void
    {
        $this->assertRefused($this->generate([
            'logo_url' => self::url('/file/image.svg?type=image/png'),
            'logo_b64' => 'data:image/png;base64,' . base64_encode(LogoFixtures::png(7, 11)),
        ]));
    }

    public function testLogoAndPaidStampRenderTogether(): void
    {
        $payload = $this->payload(['logo_url' => self::url('/file/ok.png')]);
        $payload['paid'] = true;

        $response = $this->postJson(self::ENDPOINT, $payload);

        $response->assertStatus(201);
        // The logo and the 120 x 71 paid stamp (a local file under public/img).
        $this->assertSame(['3x5', '120x71'], self::pdfImages($response->getContent()));
    }

    // Refused content

    public static function refusedContent(): array
    {
        return [
            'svg served as png' => ['/file/image.svg?type=image/png', 'not an allowed image'],
            'svg served as svg' => ['/file/image.svg?type=image/svg%2Bxml', 'not an allowed image'],
            'html served as png' => ['/file/page.html?type=image/png', 'not an allowed image'],
            'svg then png' => ['/file/svg-then-png.svg?type=image/png', 'not an allowed image'],
            'empty body' => ['/file/empty.png?type=image/png', 'not an allowed image'],
            'truncated png' => ['/file/truncated.png?type=image/png', 'not an allowed image'],
            '2001 px wide' => ['/file/wide.png?type=image/png', 'not an allowed image'],
            '2001 px tall' => ['/file/tall.png?type=image/png', 'not an allowed image'],
            'not found' => ['/status/404/ok.png', 'HTTP 404'],
            'server error' => ['/status/500/ok.png', 'HTTP 500'],
            'no content' => ['/status/204/ok.png', 'HTTP 204'],
        ];
    }

    #[DataProvider('refusedContent')]
    public function testRefusesContent(string $path, string $reason): void
    {
        $this->assertSame($reason, $this->reason(self::url($path)));
    }

    #[DataProvider('refusedContent')]
    public function testGenerateRefusesContentWithAGenericError(string $path, string $reason): void
    {
        $this->assertRefused($this->generate(['logo_url' => self::url($path)]));
    }

    public function testAcceptsTheMaximumDimensions(): void
    {
        $this->assertStringStartsWith('data:image/png;base64,', app(RemoteLogo::class)->fetchAsDataUri(self::url('/file/at-max-px.png')));
    }

    // Redirects

    public static function redirects(): array
    {
        return ['301' => [301], '302' => [302], '303' => [303], '307' => [307], '308' => [308]];
    }

    #[DataProvider('redirects')]
    public function testDoesNotFollowRedirects(int $code): void
    {
        $this->assertRefused($this->generate(['logo_url' => self::url("/redirect/{$code}")]));

        $this->assertSame(["/redirect/{$code}"], $this->captured());
    }

    public function testRedirectTargetIsReachableWhenFollowed(): void
    {
        // Positive control for testDoesNotFollowRedirects: a client that follows redirects does
        // reach /redirect-target on this server.
        (new Client(['http_errors' => false]))->get('http://' . self::LOOPBACK . ':' . self::$port . '/redirect/302');

        $this->assertSame(['/redirect/302', '/redirect-target'], $this->captured());
    }

    // Host guard

    public static function refusedHosts(): array
    {
        return [
            'loopback' => [['loopback.example' => ['127.0.0.1']], 'loopback.example'],
            'private' => [['private.example' => ['10.0.0.1']], 'private.example'],
            'metadata' => [['metadata.example' => ['169.254.169.254']], 'metadata.example'],
            'public and loopback' => [['mixed.example' => ['93.184.216.34', '127.0.0.1']], 'mixed.example'],
            'unresolvable' => [[], 'nxdomain.example'],
            'loopback literal' => [[], '127.0.0.1'],
            'metadata literal' => [[], '169.254.169.254'],
        ];
    }

    #[DataProvider('refusedHosts')]
    public function testRefusesHostsThatAreNotPublic(array $answers, string $host): void
    {
        // No trusted address: the stand-in server on 127.0.0.1 is now off limits too.
        $this->guard($answers);

        $this->assertSame('host not allowed', $this->reason(self::url('/file/ok.png', $host)));
        $this->assertSame([], $this->captured());
    }

    public function testGenerateRefusesAHostThatResolvesToAPrivateAddressAtFetchTime(): void
    {
        // Validation saw a public address; the lookup made for the download answers loopback.
        $this->guard([self::HOST => [self::LOOPBACK]]);

        $this->assertRefused($this->generate(['logo_url' => self::url('/file/ok.png')]));
        $this->assertSame([], $this->captured());
    }

    // Size

    public function testAcceptsABodyOfExactlyTheMaximumSize(): void
    {
        $uri = app(RemoteLogo::class)->fetchAsDataUri(self::url('/file/at-max-bytes.png'));

        $this->assertSame(RemoteLogo::MAX_BYTES, strlen(base64_decode(substr($uri, strlen('data:image/png;base64,')))));
    }

    public static function oversizeBodies(): array
    {
        return [
            'one byte over' => ['/file/over-max-bytes.png'],
            'announced larger than it is' => ['/file/ok.png?length=' . (RemoteLogo::MAX_BYTES + 1)],
            'streamed without length, one byte over' => ['/stream/' . (RemoteLogo::MAX_BYTES + 1)],
            'streamed without length, ten times the limit' => ['/stream/' . (10 * RemoteLogo::MAX_BYTES)],
        ];
    }

    #[DataProvider('oversizeBodies')]
    public function testStopsReadingAtTheMaximumSize(string $path): void
    {
        $start = microtime(true);

        $this->assertSame('too large', $this->reason(self::url($path)));
        $this->assertLessThan(self::TEST_TIMEOUT_SECONDS, microtime(true) - $start, 'cut by the timeout, not by the size limit');
    }

    public function testRefusesAnAbsurdContentLength(): void
    {
        // cURL rejects a length it cannot represent before the body: a transfer failure.
        $this->assertSame('transfer failed', $this->reason(self::url('/file/ok.png?length=99999999999999999999999')));
    }

    public function testStreamOfExactlyTheMaximumSizeIsReadToTheEnd(): void
    {
        // A PNG signature followed by zeros: read completely, then refused as an image.
        $this->assertSame('not an allowed image', $this->reason(self::url('/stream/' . RemoteLogo::MAX_BYTES)));
    }

    public function testBodyShorterThanItsContentLengthIsRefused(): void
    {
        $this->assertNotSame('too large', $this->reason(self::url('/file/at-max-px.png?length=100')));
    }

    // Transfer failures

    public function testAbandonsASlowServer(): void
    {
        $start = microtime(true);

        $this->assertSame('transfer failed', $this->reason(self::url('/sleep/3/ok.png')));
        $this->assertLessThan(self::TEST_TIMEOUT_SECONDS + 1, microtime(true) - $start);
        $this->waitForServerIdle();
    }

    public function testConnectionRefused(): void
    {
        $closedPort = self::freePort();

        $this->assertSame('transfer failed', $this->reason('http://' . self::HOST . ":{$closedPort}/file/ok.png"));
    }

    public function testGenerateReportsTransferFailuresWithAGenericError(): void
    {
        $this->assertRefused($this->generate(['logo_url' => self::url('/sleep/3/ok.png')]));
        $this->waitForServerIdle();
    }

    public function testDefaultTimeoutIsTenSeconds(): void
    {
        $this->assertSame(10, RemoteLogo::TIMEOUT_SECONDS);
        $timeout = (new \ReflectionProperty(RemoteLogo::class, 'timeoutSeconds'))->getValue(new RemoteLogo());
        $this->assertEquals(10, $timeout);
    }

    // Dompdf makes no request of its own

    public function testDompdfRemoteAccessIsDisabled(): void
    {
        $this->assertFalse(PDF::dompdfOptions()->getIsRemoteEnabled());
    }

    public function testDompdfDoesNotFetchAnHttpImage(): void
    {
        // Bypasses the controller: an http URL that reaches the template must not be fetched.
        $company = ['summary' => 'Company Inc', 'address_line_1' => '1 Company street', 'logo_url' => 'http://' . self::LOOPBACK . ':' . self::$port . '/file/ok.png'];
        $customer = ['summary' => 'Customer Inc', 'address_line_1' => '1 Customer street'];
        $items = [['title' => 'Consulting', 'price' => 100, 'quantity' => 1, 'tax' => 0, 'total' => 100]];

        $pdf = (new PDF('INV-1', 'EUR', 'en', '14 Nov 2023', '14 Dec 2023', false, null, null, null, $items, $customer, $company, 100, 0, 100))->build();

        $this->assertStringStartsWith('%PDF-', $pdf);
        $this->assertSame([], $this->captured());
    }
}
