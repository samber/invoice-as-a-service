<?php

namespace App\Helpers;

use Log;
use GuzzleHttp;
use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\HandlerStack;

use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemException;
use League\Flysystem\Ftp\FtpAdapter;
use League\Flysystem\Ftp\FtpConnectionOptions;

class Storage
{
    // Applies to the connection and to each FTP command: a black-holed host holds the request this long.
    public const FTP_TIMEOUT_SECONDS = 60;

    // Status codes of the 3xx class (RFC 9110 section 15.4).
    private const HTTP_REDIRECT_MIN = 300;
    private const HTTP_REDIRECT_MAX = 399;

    // Content type of the S3 object.
    private const S3_CONTENT_TYPE = 'application/pdf';

    private $doc;

    public function __construct($doc)
    {
        $this->doc = $doc;
    }

    /**
     * PUTs the PDF to a presigned URL. The URL always comes from the API caller (there is no
     * instance-wide S3 destination), so its host must resolve to public addresses and the
     * connection is pinned to the addresses that were checked. Redirects are not followed.
     */
    public function uploadS3($presigned_url)
    {
        Log::info("Uploading invoice to S3 => " . $presigned_url);

        try {
            $pinning = app(PublicHost::class)->curlOptionsFor($presigned_url);

            // The cURL handler is required: the pinning is a cURL option, which other handlers ignore.
            $client = new GuzzleHttp\Client(['handler' => HandlerStack::create(new CurlHandler())]);
            $res = $client->request('PUT', $presigned_url, [
                // S3 stores the request body as the object, so it is sent raw. A URL presigned with
                // another content type is rejected by S3 (signature mismatch).
                'headers' => ['Content-Type' => self::S3_CONTENT_TYPE],
                'body' => $this->doc,
                'timeout' => config('services.s3.timeout'),
                // A redirect target would be neither checked nor pinned.
                'allow_redirects' => false,
                'curl' => $pinning,
            ]);
        } catch (HostNotAllowed $err) {
            return [
                'uploaded' => false,
                'reason' => 'Host not allowed',
                'message' => 'The S3 URL is not allowed.',
            ];
        } catch (GuzzleHttp\Exception\ResponseException $err) {
            // Guzzle 8 exposes the response only on ResponseException (4xx, 5xx, too many redirects...).
            $message = \GuzzleHttp\Psr7\Message::toString($err->getResponse());
            Log::error($message);

            return [
                'uploaded' => false,
                'reason' => $err->getResponse()->getReasonPhrase(),
                'message' => explode("\r\n", $message),
            ];
        } catch (GuzzleHttp\Exception\GuzzleException $err) {
            // Failures without a response (connection, DNS, TLS, timeout...): the exception text names the URL.
            return self::s3ConnectionFailure();
        }

        $code = $res->getStatusCode();
        if ($code >= 300 && $code < 400) {
            // Neither the Location header nor the body is returned.
            $reason = Response::$statusTexts[$code] ?? 'Unknown Status';

            return [
                'uploaded' => false,
                'reason' => $reason,
                'message' => "HTTP {$code} {$reason}",
            ];
        }

        return [
            'uploaded' => true,
            'path' => preg_replace('/\?.*/', '', $presigned_url),
        ];
    }

    private static function s3ConnectionFailure(): array
    {
        return [
            'uploaded' => false,
            'reason' => 'Connection failed',
            'message' => 'The S3 URL could not be reached.',
        ];
    }


    /**
     * [uploadFTP description]
     * @param  array $FTPcredentials The credentials for the FTP server
     * @return array                 Upload's result
     */
    public function uploadFTP($FTPcredentials, $fileName) {
        if (!Str::endsWith($FTPcredentials["path"], "/")) {
            $FTPcredentials["path"] = $FTPcredentials["path"] . "/";
        }

        $adapter = new FtpAdapter(FtpConnectionOptions::fromArray([
            'host' => $FTPcredentials["host"],
            'username' => $FTPcredentials["username"],
            'password' => $FTPcredentials["password"],
            'port' => isset($FTPcredentials["port"]) ? $FTPcredentials["port"] : 21,
            'root' => $FTPcredentials["path"],
            'passive' => isset($FTPcredentials["passive"]) ? $FTPcredentials["passive"] : true,
            'ssl' => isset($FTPcredentials["ssl"]) ? $FTPcredentials["ssl"] : false,
            'timeout' => self::FTP_TIMEOUT_SECONDS
        ]));

        $filesystem = new Filesystem($adapter, ['visibility' => 'public']);

        // Flysystem connects lazily: connection and write errors both surface from write().
        try {
            $filesystem->write($fileName, $this->doc);
        } catch (FilesystemException $e) {
            return [
                'uploaded' => false,
                'message' => $e->getMessage(),
                'path' => null,
            ];
        }

        return [
            'uploaded' => true,
            'message' => null,
            'path' => $FTPcredentials["path"] . $fileName
        ];
    }

    public function uploadWebhook($webhookSettings, $fileName, $request) {
        $url = $webhookSettings['url'];
        // Optional field: a body that sets its own url gets no env headers.
        $headers = $webhookSettings['headers'] ?? [];
        // Env headers come from JSON ({"x-version": 2}) and Guzzle 8 rejects non-string header values
        // that Guzzle 7 cast silently.
        $headers = array_map(fn ($value) => is_scalar($value) ? (string) $value : $value, $headers);
        $strRequest = json_encode($request);

        Log::info("Uploading invoice to webhook => " . $url);

        try {
            $client = new GuzzleHttp\Client();
            $res = $client->request('POST', $url, [
                'multipart' => [
                    [
                        'name' => 'file',
                        'contents' => $this->doc,
                        'filename' => $fileName,
                    ],
                    [
                        'name' => 'request',
                        'contents' => $strRequest,
                    ],
                ],
                'headers' => $headers,
                'timeout' => 30,
            ]);
        } catch (GuzzleHttp\Exception\ResponseException $err) {
            Log::error(\GuzzleHttp\Psr7\Message::toString($err->getResponse()));

            return self::webhookFailure($err);
        } catch (GuzzleHttp\Exception\TransferException $err) {
            // Connection, DNS and TLS failures: there is no HTTP response to report.
            return self::webhookFailure($err);
        }

        return [
            'uploaded' => true,
            'path' => $url,
            'method' => 'POST',
        ];
    }

    /**
     * Failure result of a webhook call. It carries the status code and its standard reason phrase and
     * nothing else: the remote body, headers, custom reason phrase, URL and exception text stay out
     * of the API response.
     */
    private static function webhookFailure(\Throwable $err): array
    {
        if ($err instanceof GuzzleHttp\Exception\ResponseException) {
            $code = $err->getResponse()->getStatusCode();
            $reason = Response::$statusTexts[$code] ?? 'Unknown Status';

            return [
                'uploaded' => false,
                'reason' => $reason,
                'message' => "HTTP {$code} {$reason}",
            ];
        }

        return [
            'uploaded' => false,
            'reason' => 'Connection failed',
            'message' => 'The webhook could not be reached.',
        ];
    }

    /**
     * Guzzle options of the Zapier request. Every key must be a Guzzle request option: Guzzle ignores
     * unknown keys silently. The body is multipart only, and Guzzle's `json` option would replace the
     * multipart body, so the data travels in the multipart parts alone.
     */
    private function zapierRequestOptions($fileName, $strRequest): array
    {
        return [
            'multipart' => [
                [
                    'name' => 'file',
                    'contents' => $this->doc,
                    'filename' => $fileName,
                ],
                [
                    'name' => 'filename',
                    'contents' => $fileName,
                ],
                [
                    'name' => 'extension',
                    'contents' => 'pdf',
                ],
                [
                    'name' => 'request',
                    'contents' => $strRequest,
                ],
            ],
            'timeout' => 30,
            // A hook URL that answers with a redirect is not followed: the target is chosen by the remote host.
            'allow_redirects' => false,
        ];
    }

    public function uploadZapier($zapierSettings, $fileName, $request) {
        $url = $zapierSettings['zap_url'];
        $strRequest = json_encode($request);
        // A name that sanitizes to nothing keeps the default one.
        if (isset($zapierSettings['filename']))
            $fileName = FileName::sanitize($zapierSettings['filename'], $fileName);

        Log::info("Uploading invoice to Zapier => " . $url);

        try {
            $client = new GuzzleHttp\Client();
            $res = $client->request('POST', $url, $this->zapierRequestOptions($fileName, $strRequest));
        } catch (GuzzleHttp\Exception\ResponseException $err) {
            $message = \GuzzleHttp\Psr7\Message::toString($err->getResponse());
            Log::error($message);

            return [
                'uploaded' => false,
                'reason' => $err->getResponse()->getReasonPhrase(),
                'message' => explode("\r\n", $message),
            ];
        } catch (GuzzleHttp\Exception\TransferException $err) {
            // No response to report. Guzzle 8 reports more failures as NetworkException instead of
            // RequestException, so every transfer failure without a response ends up here.
            return [
                'uploaded' => false,
                'reason' => NULL,
                'message' => NULL,
            ];
        }

        // Redirects are not followed, so a 3xx is the final answer and the delivery did not happen.
        // Only the status line is reported: the Location header and the body stay out of the result.
        $status = $res->getStatusCode();
        if ($status >= self::HTTP_REDIRECT_MIN && $status <= self::HTTP_REDIRECT_MAX) {
            $reason = Response::$statusTexts[$status] ?? 'Unknown Status';

            return [
                'uploaded' => false,
                'reason' => $reason,
                'message' => "HTTP {$status} {$reason}",
            ];
        }

        return [
            'uploaded' => true,
            'path' => $url,
            'method' => 'POST',
        ];
    }

}
