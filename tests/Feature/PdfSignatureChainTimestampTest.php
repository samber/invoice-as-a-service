<?php

namespace Tests\Feature;

use App\Helpers\Der;
use App\Helpers\PdfSigner;
use App\Helpers\Timestamper;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use RuntimeException;
use Tests\TestCase;

/**
 * Certificate chain and RFC 3161 timestamp of the PDF signature. The certificates are real
 * (generated with the openssl CLI) and the timestamp authority is `openssl ts` behind a mocked HTTP client.
 */
class PdfSignatureChainTimestampTest extends TestCase
{
    private const TSA_URL = 'https://tsa.example.test/tsr';

    private string $dir;

    /** @var string[] DER bodies of the requests the fake authority received */
    private array $tsaRequests = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = sys_get_temp_dir() . '/pdfsig-chain-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0700);

        // root -> intermediate -> leaf, each with the extensions a validator expects.
        $this->openssl("req -x509 -newkey rsa:2048 -nodes -keyout root.key -out root.crt -days 1 -subj /CN=Test-Root -addext basicConstraints=critical,CA:TRUE");
        $this->issue('inter', 'Test-Intermediate', 'root', 'basicConstraints=critical,CA:TRUE');
        $this->issue('leaf', 'Test Leaf', 'inter', "basicConstraints=CA:FALSE\nkeyUsage=digitalSignature");
        // Timestamp authority certificate: extendedKeyUsage timeStamping is mandatory for `openssl ts`.
        $this->openssl("req -x509 -newkey rsa:2048 -nodes -keyout tsa.key -out tsa.crt -days 1 -subj /CN=Test-TSA -addext basicConstraints=CA:FALSE -addext extendedKeyUsage=critical,timeStamping");
        file_put_contents($this->dir . '/tsa.cnf', implode("\n", [
            '[ tsa ]', 'default_tsa = tsa1',
            '[ tsa1 ]',
            "serial = {$this->dir}/tsa.serial", 'crypto_device = builtin',
            "signer_cert = {$this->dir}/tsa.crt", "signer_key = {$this->dir}/tsa.key",
            "certs = {$this->dir}/tsa.crt", 'signer_digest = sha256',
            'default_policy = 1.2.3.4.1', 'digests = sha256', 'accuracy = secs:1', 'ordering = yes', 'tsa_name = yes',
        ]) . "\n");
        file_put_contents($this->dir . '/tsa.serial', "01\n");

        $this->configure();
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->dir);
        parent::tearDown();
    }

    private function openssl(string $args): void
    {
        exec(sprintf('cd %s && openssl %s 2>&1', escapeshellarg($this->dir), $args), $output, $status);
        $this->assertSame(0, $status, "openssl $args failed:\n" . implode("\n", $output));
    }

    private function issue(string $name, string $cn, string $issuer, string $extensions): void
    {
        file_put_contents("{$this->dir}/$name.ext", $extensions . "\n");
        $this->openssl("req -newkey rsa:2048 -nodes -keyout $name.key -out $name.csr -subj " . escapeshellarg("/CN=$cn"));
        $this->openssl("x509 -req -in $name.csr -CA $issuer.crt -CAkey $issuer.key -set_serial " . random_int(2, 9999) . " -days 1 -extfile $name.ext -out $name.crt");
    }

    private function file(string $name): string
    {
        return (string) file_get_contents($this->dir . '/' . $name);
    }

    private function configure(array $override = []): void
    {
        config(['services.pdf_sign' => array_replace([
            'cert' => $this->file('leaf.crt'),
            'cert_file_path' => null,
            'key' => $this->file('leaf.key'),
            'key_file_path' => null,
            'key_passphrase' => null,
            'chain' => null,
            'chain_file_path' => null,
            'timestamp_url' => null,
            'timestamp_timeout' => 10,
        ], $override)]);
    }

    /**
     * Fake authority: answers every request with a real `openssl ts` reply. $respond may replace
     * the reply (to test refusals and mismatches).
     */
    private function fakeAuthority(?callable $respond = null): void
    {
        $handler = new MockHandler([function (RequestInterface $request) use ($respond) {
            $this->assertSame('POST', $request->getMethod());
            $this->assertSame(self::TSA_URL, (string) $request->getUri());
            $this->assertSame('application/timestamp-query', $request->getHeaderLine('Content-Type'));
            $body = (string) $request->getBody();
            $this->tsaRequests[] = $body;

            return $respond !== null ? $respond($body) : new Response(200, [], $this->tsaReply($body));
        }]);
        $this->app->bind(Timestamper::class, fn ($app, array $params) => new Timestamper(
            $params['url'],
            $params['timeoutSeconds'],
            new Client(['handler' => HandlerStack::create($handler)]),
        ));
    }

    private function tsaReply(string $query): string
    {
        $this->assertNotFalse(file_put_contents("{$this->dir}/req.tsq", $query));
        $this->openssl('ts -reply -queryfile req.tsq -config tsa.cnf -out resp.tsr');

        return $this->file('resp.tsr');
    }

    private function generate(): string
    {
        $response = $this->postJson('/api/invoice/generate', [
            'id' => 'INV-1',
            'currency' => 'EUR',
            'lang' => 'en',
            'date' => 1700000000,
            'due_date' => 1702592000,
            'items' => [['title' => 'Consulting', 'price' => 100, 'quantity' => 2, 'tax' => 20]],
            'customer' => ['summary' => 'Customer Inc', 'address_line_1' => '1 Customer street'],
            'company' => ['summary' => 'Company Inc', 'address_line_1' => '1 Company street'],
        ]);
        $response->assertStatus(201);

        return $response->getContent();
    }

    /**
     * @return array{0:string,1:string} the DER CMS signature and the bytes it covers
     */
    private function splitSigned(string $pdf): array
    {
        $this->assertSame(1, preg_match('/\/ByteRange \[(\d+) (\d+) (\d+) (\d+)\]/', $pdf, $r));
        [, , $b, $c] = array_map('intval', $r);
        $padded = hex2bin(substr($pdf, $b + 1, $c - $b - 2));
        $lengthBytes = ord($padded[1]) & 0x7F;
        $length = 0;
        for ($i = 0; $i < $lengthBytes; $i++) {
            $length = ($length << 8) | ord($padded[2 + $i]);
        }

        return [substr($padded, 0, 2 + $lengthBytes + $length), substr($pdf, 0, $b) . substr($pdf, $c)];
    }

    /**
     * The signature value and the unsigned attributes of the only SignerInfo.
     *
     * @return array{0:string,1:?string}
     */
    private function signerInfoParts(string $cms): array
    {
        $contentInfo = Der::children($cms)[0];
        $explicit = Der::children($contentInfo['content'])[1];
        $signedData = Der::children($explicit['content'])[0];
        $parts = Der::children($signedData['content']);
        $signerInfo = Der::children(Der::children(end($parts)['content'])[0]['content']);
        $signature = null;
        $unsigned = null;
        foreach ($signerInfo as $field) {
            if ($field['tag'] === 0x04) {
                $signature = $field['content'];
            }
            if ($field['tag'] === 0xA1) {
                $unsigned = $field['raw'];
            }
        }

        return [$signature, $unsigned];
    }

    /**
     * Verifies the CMS like a reader: against the signed bytes, up to $caFile (a negative result is
     * meaningful only next to a positive one).
     */
    private function verifies(string $cms, string $signed, string $caFile): bool
    {
        file_put_contents("{$this->dir}/sig.der", $cms);
        file_put_contents("{$this->dir}/signed.bin", $signed);
        exec(sprintf(
            'cd %s && openssl cms -verify -inform DER -in sig.der -content signed.bin -binary -CAfile %s -purpose any -out /dev/null 2>&1',
            escapeshellarg($this->dir),
            escapeshellarg($caFile),
        ), $output, $status);

        return $status === 0;
    }

    private function certificateCount(string $cms): int
    {
        file_put_contents("{$this->dir}/sig.der", $cms);
        exec(sprintf('cd %s && openssl pkcs7 -inform DER -in sig.der -print_certs -noout 2>&1', escapeshellarg($this->dir)), $output);

        return count(array_filter($output, fn ($line) => str_starts_with($line, 'subject=')));
    }

    public function testWithoutChainReaderCannotReachTheRoot(): void
    {
        // Negative control for the chain test below: the intermediate is not embedded, so the root does not validate.
        [$cms, $signed] = $this->splitSigned($this->generate());

        $this->assertSame(1, $this->certificateCount($cms));
        $this->assertFalse($this->verifies($cms, $signed, "{$this->dir}/root.crt"));
    }

    public function testChainIsEmbeddedAndReaderReachesTheRoot(): void
    {
        $this->configure(['chain' => $this->file('inter.crt')]);

        [$cms, $signed] = $this->splitSigned($this->generate());

        $this->assertSame(2, $this->certificateCount($cms));
        $this->assertTrue($this->verifies($cms, $signed, "{$this->dir}/root.crt"));
    }

    public function testChainFromFileWithNoiseBetweenBlocks(): void
    {
        // CA bundles and `openssl s_client` output carry text between the PEM blocks.
        $bundle = "subject=/CN=Test-Intermediate\n" . $this->file('inter.crt') . "\nsubject=/CN=Test-Root\n" . $this->file('root.crt');
        file_put_contents("{$this->dir}/chain.pem", $bundle);
        $this->configure(['chain_file_path' => "{$this->dir}/chain.pem"]);

        [$cms] = $this->splitSigned($this->generate());

        $this->assertSame(3, $this->certificateCount($cms));
    }

    public function testChainWithoutCertificateThrows(): void
    {
        $this->configure(['chain' => 'not a certificate']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('holds no PEM X.509 certificate');
        PdfSigner::fromConfig();
    }

    public function testChainWithBrokenCertificateThrows(): void
    {
        $this->configure(['chain' => "-----BEGIN CERTIFICATE-----\nAAAA\n-----END CERTIFICATE-----"]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('invalid PEM X.509 certificate');
        PdfSigner::fromConfig();
    }

    public function testChainWithoutSigningKeyThrows(): void
    {
        $this->configure(['cert' => null, 'key' => null, 'chain' => $this->file('inter.crt')]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('no certificate and private key');
        PdfSigner::fromConfig();
    }

    public function testTimestampUrlWithoutSigningKeyThrows(): void
    {
        $this->configure(['cert' => null, 'key' => null, 'timestamp_url' => self::TSA_URL]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('no certificate and private key');
        PdfSigner::fromConfig();
    }

    public function testNothingConfiguredStillMeansNoSignature(): void
    {
        $this->configure(['cert' => null, 'key' => null]);

        $this->assertNull(PdfSigner::fromConfig());
    }

    public function testTimestampIsEmbeddedAndBoundToTheSignature(): void
    {
        $this->fakeAuthority();
        $this->configure(['timestamp_url' => self::TSA_URL, 'chain' => $this->file('inter.crt')]);

        $pdf = $this->generate();
        [$cms, $signed] = $this->splitSigned($pdf);

        // The reply is a valid timestamp for the request we sent.
        $this->assertCount(1, $this->tsaRequests);
        $this->openssl('ts -verify -in resp.tsr -queryfile req.tsq -CAfile tsa.crt');

        // The request covers the signature value: SHA-256 of it is the message imprint.
        [$signature, $unsigned] = $this->signerInfoParts($cms);
        $this->assertNotNull($unsigned, 'no unsigned attributes');
        $this->assertStringContainsString(hash('sha256', $signature, true), $this->tsaRequests[0]);

        // The token is the reply's TimeStampToken, under the id-aa-timeStampToken attribute.
        $token = Der::children(Der::children($this->file('resp.tsr'))[0]['content'])[1]['raw'];
        $this->assertStringContainsString($token, $unsigned);
        $this->assertStringContainsString("\x2A\x86\x48\x86\xF7\x0D\x01\x09\x10\x02\x0E", $unsigned);

        // Unsigned attributes sit outside the signed data: the signature still verifies, chain included.
        $this->assertTrue($this->verifies($cms, $signed, "{$this->dir}/root.crt"));
        // Room was reserved for the token: 8 KB of signature, 8 KB for the timestamp, plus the chain (hex doubles it).
        $this->assertSame(1, preg_match('/\/Contents <([0-9A-F]+)>/', $pdf, $contents));
        $this->assertGreaterThanOrEqual(2 * (8192 + 8192), strlen($contents[1]));
        $this->assertStringEndsWith("%%EOF\n", $pdf);
    }

    public function testRefusedTimestampFailsTheRequest(): void
    {
        // PKIStatus 2 (rejection), no token.
        $this->fakeAuthority(fn () => new Response(200, [], "\x30\x05\x30\x03\x02\x01\x02"));
        $this->configure(['timestamp_url' => self::TSA_URL]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('refused the request (status 2)');
        $this->generate_without_http();
    }

    public function testReplyForAnotherRequestIsRejected(): void
    {
        // A valid reply to a different imprint: replayed or mixed up on the way.
        file_put_contents("{$this->dir}/other.txt", 'another document');
        $this->openssl('ts -query -data other.txt -sha256 -cert -out other.tsq');
        $other = $this->tsaReply($this->file('other.tsq'));
        $this->fakeAuthority(fn () => new Response(200, [], $other));
        $this->configure(['timestamp_url' => self::TSA_URL]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('does not match the request');
        $this->generate_without_http();
    }

    public function testAuthorityServerErrorFailsTheRequest(): void
    {
        $this->fakeAuthority(fn () => new Response(500, [], 'boom'));
        $this->configure(['timestamp_url' => self::TSA_URL]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Timestamp authority request failed');
        $this->generate_without_http();
    }

    public function testGarbageReplyFailsTheRequest(): void
    {
        $this->fakeAuthority(fn () => new Response(200, [], 'not DER at all'));
        $this->configure(['timestamp_url' => self::TSA_URL]);

        $this->expectException(RuntimeException::class);
        $this->generate_without_http();
    }

    public function testOversizedReplyIsRejected(): void
    {
        $this->fakeAuthority(fn () => new Response(200, [], str_repeat("\x00", 70000)));
        $this->configure(['timestamp_url' => self::TSA_URL]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('too large');
        $this->generate_without_http();
    }

    public function testTimestampUrlMustBeHttp(): void
    {
        $this->configure(['timestamp_url' => 'ftp://tsa.example.test/']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('http(s) URL');
        PdfSigner::fromConfig();
    }

    public function testTimestampTimeoutMustBePositive(): void
    {
        $this->configure(['timestamp_url' => self::TSA_URL, 'timestamp_timeout' => 0]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('at least 1 second');
        PdfSigner::fromConfig();
    }

    /**
     * Signs a minimal PDF directly: the HTTP layer would turn the exception into a 500 response.
     */
    private function generate_without_http(): void
    {
        $pdf = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n2 0 obj\n<< /Type /Pages /Kids [3 0 R] /Count 1 >>\nendobj\n"
            . "3 0 obj\n<< /Type /Page /Parent 2 0 R /MediaBox [0 0 10 10] >>\nendobj\n";
        $offsets = [];
        foreach ([1, 2, 3] as $id) {
            $offsets[$id] = strpos($pdf, "$id 0 obj");
        }
        $xref = strlen($pdf);
        $pdf .= "xref\n0 4\n0000000000 65535 f \n";
        foreach ($offsets as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }
        $pdf .= "trailer\n<< /Size 4 /Root 1 0 R >>\nstartxref\n$xref\n%%EOF\n";

        PdfSigner::fromConfig()->sign($pdf);
    }
}
