<?php

namespace App\Helpers;

use GuzzleHttp;
use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\HandlerStack;
use Psr\Http\Message\ResponseInterface;

/**
 * Downloads company.logo_url before the render and hands Dompdf the image as a data: URI, so
 * Dompdf itself never makes a network request. The host must resolve to public addresses only and
 * the connection is pinned to them (PublicHost), redirects are not followed, TLS is verified, the
 * body is cut at MAX_BYTES and the bytes must be an image ImageVerifier accepts.
 *
 * Resolved from the container: tests bind an instance with a shorter timeout.
 */
class RemoteLogo
{
    // Whole download, connection included: a slow logo server must not hold the request.
    public const TIMEOUT_SECONDS = 10;

    // A reachable host accepts a connection well within this; the rest of TIMEOUT_SECONDS is left
    // for the transfer.
    public const CONNECT_TIMEOUT_SECONDS = 5;

    // In the range of the largest company.logo_b64 (2,800,000 base64 characters decode to about
    // 2,100,000 bytes), so both ways of sending a logo get about the same budget.
    public const MAX_BYTES = 2_000_000;

    // Only these are drawn; the header only tells the server what is wanted, the bytes decide.
    private const ACCEPT = 'image/png, image/jpeg, image/gif, image/bmp';

    private float $timeoutSeconds;

    public function __construct(float $timeoutSeconds = self::TIMEOUT_SECONDS)
    {
        $this->timeoutSeconds = $timeoutSeconds;
    }

    /**
     * The validation error returned for any failure. It names no host, address or remote content.
     */
    public static function errorMessage(): string
    {
        return sprintf(
            'The company.logo_url image could not be used. It must be a png, jpeg, gif or bmp image of at most %s bytes and %d x %d pixels, served with HTTP 200 (no redirect) by a public host within %d seconds.',
            number_format(self::MAX_BYTES),
            ImageVerifier::MAX_DIMENSION_PX,
            ImageVerifier::MAX_DIMENSION_PX,
            self::TIMEOUT_SECONDS,
        );
    }

    /**
     * @return string data:<mime>;base64,<image>
     *
     * @throws LogoNotFetched
     */
    public function fetchAsDataUri(string $url): string
    {
        $bytes = $this->download($url);

        $mime = ImageVerifier::mimeType($bytes);
        if ($mime === null) {
            throw new LogoNotFetched('not an allowed image');
        }

        return 'data:' . $mime . ';base64,' . base64_encode($bytes);
    }

    /** @throws LogoNotFetched */
    private function download(string $url): string
    {
        try {
            $pinning = app(PublicHost::class)->curlOptionsFor($url);
        } catch (HostNotAllowed) {
            throw new LogoNotFetched('host not allowed');
        }

        $sink = new SizeLimitedStream(self::MAX_BYTES);
        $announcedTooLarge = false;

        try {
            // The cURL handler is required: the pinning is a cURL option, which other handlers ignore.
            $client = new GuzzleHttp\Client(['handler' => HandlerStack::create(new CurlHandler())]);
            $response = $client->request('GET', $url, [
                'timeout' => $this->timeoutSeconds,
                'connect_timeout' => min(self::CONNECT_TIMEOUT_SECONDS, $this->timeoutSeconds),
                // A redirect target would be neither checked nor pinned.
                'allow_redirects' => false,
                'http_errors' => false,
                'verify' => true,
                // The size limit applies to the bytes received: no decompression can inflate them.
                'decode_content' => false,
                'headers' => ['Accept' => self::ACCEPT, 'Accept-Encoding' => 'identity'],
                'curl' => $pinning,
                'sink' => $sink,
                // Stops before the body when the server announces too much. A missing or wrong
                // Content-Length is still caught by the sink.
                'on_headers' => function (ResponseInterface $response) use (&$announcedTooLarge): void {
                    $length = $response->getHeaderLine('Content-Length');
                    // (int) saturates at PHP_INT_MAX on an oversized number, which still counts as too large.
                    if (ctype_digit($length) && (int) $length > self::MAX_BYTES) {
                        $announcedTooLarge = true;

                        throw new \RuntimeException('The announced body is larger than the allowed size.');
                    }
                },
            ]);
        } catch (GuzzleHttp\Exception\GuzzleException) {
            // The exception text names the URL: only a reason code goes further.
            throw new LogoNotFetched($sink->exceeded() || $announcedTooLarge ? 'too large' : 'transfer failed');
        }

        $status = $response->getStatusCode();
        if ($status !== 200) {
            throw new LogoNotFetched("HTTP {$status}");
        }

        $sink->rewind();

        return $sink->getContents();
    }
}
