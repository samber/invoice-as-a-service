<?php

namespace Tests\Unit;

use App\Logging\RedactSensitiveData;
use DateTimeImmutable;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use Monolog\Level;
use Monolog\LogRecord;
use RuntimeException;
use Stringable;
use Tests\TestCase;

class RedactSensitiveDataTest extends TestCase
{
    private const SIGNED_QUERY = 'X-Amz-Algorithm=AWS4-HMAC-SHA256&X-Amz-Credential=AKIAIOSFODNN7EXAMPLE%2F20261129%2Feu-west-1%2Fs3%2Faws4_request'
        . '&X-Amz-Security-Token=FwoGZXIvYXdzEBYaDHqa0AP&X-Amz-Signature=5d672d79c15b13162d9279b0855cfba6789a8edb4c82c400e06b5924a6f2b5d7';

    private function record(string $message, array $context = [], array $extra = []): LogRecord
    {
        return new LogRecord(new DateTimeImmutable(), 'test', Level::Error, $message, $context, $extra);
    }

    private function redactor(array $secrets = []): RedactSensitiveData
    {
        return new RedactSensitiveData(fn () => $secrets);
    }

    private function redact(string $message, array $secrets = []): string
    {
        return ($this->redactor($secrets))($this->record($message))->message;
    }

    // ---- URLs ----

    public function testPresignedS3UrlLosesItsWholeQuery(): void
    {
        $url = 'https://bucket.s3.eu-west-1.amazonaws.com/invoices/INV-1.pdf?' . self::SIGNED_QUERY;

        $this->assertSame(
            'Uploading invoice to S3 => https://bucket.s3.eu-west-1.amazonaws.com/invoices/INV-1.pdf?[redacted]',
            $this->redact('Uploading invoice to S3 => ' . $url),
        );
    }

    public function testPresignedS3UrlInContextIsRedacted(): void
    {
        $url = 'https://bucket.s3.amazonaws.com/a.pdf?' . self::SIGNED_QUERY;
        $record = ($this->redactor())($this->record('upload', ['url' => $url, 'nested' => ['deep' => ['u' => $url]]]));

        $this->assertSame('https://bucket.s3.amazonaws.com/a.pdf?[redacted]', $record->context['url']);
        $this->assertSame('https://bucket.s3.amazonaws.com/a.pdf?[redacted]', $record->context['nested']['deep']['u']);
    }

    public function testPresignedS3UrlInExtraIsRedacted(): void
    {
        $record = ($this->redactor())($this->record('m', [], ['url' => 'https://h.example/p?X-Amz-Signature=abcdef123456']));

        $this->assertSame('https://h.example/p?[redacted]', $record->extra['url']);
    }

    public function testUserinfoIsStripped(): void
    {
        $this->assertSame('ftp://ftp.example.com:2121/in/a.pdf', $this->redact('ftp://user:s3cr3tpass@ftp.example.com:2121/in/a.pdf'));
        $this->assertSame('https://example.com/x', $this->redact('https://token-only@example.com/x'));
        $this->assertSame('connect to https://example.com failed', $this->redact('connect to https://u:p@ss@example.com failed'));
    }

    public function testUserinfoIsStrippedFromOtherSchemes(): void
    {
        $this->assertSame('smtp://smtp.example.com:587', $this->redact('smtp://mailuser:mailpass99@smtp.example.com:587'));
    }

    public function testFragmentIsRedacted(): void
    {
        $this->assertSame('see https://example.com/doc#[redacted] now', $this->redact('see https://example.com/doc#access_token=abcdefgh now'));
        $this->assertSame('https://example.com/doc?[redacted]', $this->redact('https://example.com/doc?a=1#frag'));
    }

    public function testUrlWithoutQueryIsUnchanged(): void
    {
        $text = 'Uploading invoice to webhook => https://hooks.example.com:8443/in/invoices/42';

        $this->assertSame($text, $this->redact($text));
    }

    public function testEmptyQueryMarkerKeepsTheReaderInformed(): void
    {
        $this->assertSame('https://example.com/a?[redacted]', $this->redact('https://example.com/a?'));
    }

    public function testWebhookUrlKeepsItsPathAndLosesItsQuery(): void
    {
        $this->assertSame(
            'Uploading invoice to webhook => https://api.example.com/v1/hooks/abc123/invoices?[redacted]',
            $this->redact('Uploading invoice to webhook => https://api.example.com/v1/hooks/abc123/invoices?key=zzz999&sig=1'),
        );
    }

    public function testZapierHookUrlKeepsOnlyItsPrefix(): void
    {
        $this->assertSame(
            'Uploading invoice to Zapier => https://hooks.zapier.com/hooks/catch/[redacted]',
            $this->redact('Uploading invoice to Zapier => https://hooks.zapier.com/hooks/catch/123456/abcdef1/'),
        );
        $this->assertSame(
            'x https://hooks.zapier.com/hooks/catch/[redacted] y',
            $this->redact('x HTTPS://Hooks.Zapier.com/hooks/catch/9/zz/?a=1 y'),
        );
    }

    public function testTrailingPunctuationAfterAUrlSurvives(): void
    {
        $this->assertSame('(see https://example.com/a?[redacted]).', $this->redact('(see https://example.com/a?token=abcdefgh).'));
        $this->assertSame('failed: https://example.com/a?[redacted], retry', $this->redact('failed: https://example.com/a?k=v, retry'));
    }

    public function testSeveralUrlsInOneMessage(): void
    {
        $this->assertSame(
            'https://a.example/x?[redacted] then https://b.example/y',
            $this->redact('https://a.example/x?k=1 then https://b.example/y'),
        );
    }

    public function testJsonEscapedUrlIsRedacted(): void
    {
        $json = json_encode(['url' => 'https://example.com/a/b?X-Amz-Signature=abcdef123456']);

        $this->assertStringNotContainsString('abcdef123456', $this->redact($json));
        $this->assertStringContainsString('example.com/a/b?[redacted]', $this->redact($json));
    }

    public function testGuzzleConnectExceptionMessageRedactedWhenLoggedAsMessage(): void
    {
        $e = new ConnectException(
            'cURL error 7: Failed to connect to bucket.s3.amazonaws.com port 443 for https://bucket.s3.amazonaws.com/a.pdf?' . self::SIGNED_QUERY . ' (see https://curl.haxx.se/libcurl/c/libcurl-errors.html)',
            new Request('PUT', 'https://bucket.s3.amazonaws.com/a.pdf?' . self::SIGNED_QUERY),
        );

        $out = $this->redact($e->getMessage());

        $this->assertStringNotContainsString('5d672d79c15b', $out);
        $this->assertStringNotContainsString('AKIAIOSFODNN7EXAMPLE', $out);
        $this->assertStringContainsString('https://bucket.s3.amazonaws.com/a.pdf?[redacted]', $out);
        $this->assertStringContainsString('(see https://curl.haxx.se/libcurl/c/libcurl-errors.html)', $out);
    }

    public function testThrowableInContextIsReplacedByRedactedText(): void
    {
        $previous = new RuntimeException('inner https://x.example/p?token=innersecret1');
        $e = new ConnectException(
            'cURL error 6 for https://bucket.s3.amazonaws.com/a.pdf?' . self::SIGNED_QUERY,
            new Request('PUT', 'https://bucket.s3.amazonaws.com/a.pdf?' . self::SIGNED_QUERY),
            $previous,
        );

        $record = ($this->redactor())($this->record('Upload failed', ['exception' => $e, 'other' => 1]));

        $this->assertIsString($record->context['exception']);
        $this->assertStringStartsWith('[object] (' . ConnectException::class . '(code: 0): cURL error 6', $record->context['exception'], 'same layout as Monolog prints a Throwable');
        $this->assertStringContainsString("\n[stacktrace]\n#0 ", $record->context['exception']);
        $this->assertStringContainsString("\n\nNext [object] (" . RuntimeException::class, $record->context['exception']);
        $this->assertStringContainsString(ConnectException::class, $record->context['exception']);
        $this->assertStringContainsString('https://bucket.s3.amazonaws.com/a.pdf?[redacted]', $record->context['exception']);
        $this->assertStringContainsString('https://x.example/p?[redacted]', $record->context['exception']);
        $this->assertStringContainsString(__FILE__, $record->context['exception'], 'file and line stay readable');
        $this->assertStringNotContainsString('5d672d79c15b', $record->context['exception']);
        $this->assertStringNotContainsString('innersecret1', $record->context['exception']);
        $this->assertSame(1, $record->context['other']);
    }

    public function testSecretInsideExceptionTraceIsRedacted(): void
    {
        $e = $this->throwFromFunctionTakingASecret('Authorization: Bearer tracesecret12345');

        $record = ($this->redactor())($this->record('boom', ['exception' => $e]));

        $this->assertStringNotContainsString('tracesecret12345', $record->context['exception']);
    }

    private function throwFromFunctionTakingASecret(string $header): RuntimeException
    {
        try {
            (function (string $h) {
                throw new RuntimeException('failed with ' . $h);
            })($header);
        } catch (RuntimeException $e) {
            return $e;
        }
    }

    // ---- header-like and key-like text ----

    public function testAuthorizationHeaders(): void
    {
        $this->assertSame('Authorization: [redacted]', $this->redact('Authorization: Bearer abc123def456'));
        $this->assertSame('authorization=[redacted]', $this->redact('authorization=Bearer abc123def456'));
        $this->assertSame('Proxy-Authorization: [redacted]', $this->redact('Proxy-Authorization: Basic dXNlcjpwYXNz'));
        $this->assertSame('X-Api-Key: [redacted]', $this->redact('X-Api-Key: k_live_abcdef'));
        $this->assertSame('X-Auth-Token: [redacted]', $this->redact('X-Auth-Token: tok12345678'));
    }

    public function testAuthorizationHeaderLineInsideAMultiLineHttpDump(): void
    {
        $dump = "POST /hook HTTP/1.1\r\nHost: example.com\r\nAuthorization: Bearer abc123def456\r\nContent-Length: 3\r\n\r\nabc";

        $this->assertSame(
            'POST /hook HTTP/1.1\r\nHost: example.com\r\nAuthorization: [redacted]\r\nContent-Length: 3\r\n\r\nabc',
            $this->redact($dump),
        );
    }

    public function testJsonAuthorizationHeader(): void
    {
        $this->assertSame('{"Authorization":"[redacted]","a":1}', $this->redact('{"Authorization":"Bearer abc123def456","a":1}'));
        $this->assertSame('{"X-Api-Key": "[redacted]"}', $this->redact('{"X-Api-Key": "k live abcdef"}'));
    }

    public function testJsonEncodedInsideAJsonString(): void
    {
        $inner = json_encode(['password' => 'hunter2hunter2', 'n' => 1]);
        $outer = json_encode(['request' => $inner]);

        $this->assertStringNotContainsString('hunter2hunter2', $this->redact($outer));
    }

    public function testBareBearerAndBasicTokens(): void
    {
        $this->assertSame('sent Bearer [redacted] to host', $this->redact('sent Bearer abc123def456 to host'));
        $this->assertSame('sent Basic [redacted] to host', $this->redact('sent Basic dXNlcjpwYXNz to host'));
        $this->assertSame('eyJhbGciOi: Bearer [redacted]', $this->redact('eyJhbGciOi: Bearer eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxIn0.c2ln'));
    }

    public function testOrdinaryWordsAfterBearerOrBasicAreKept(): void
    {
        $text = 'Basic Information and basic authentication; Bearer bonds';

        $this->assertSame($text, $this->redact($text));
    }

    public function testAssignmentForms(): void
    {
        $this->assertSame('login password=[redacted] ok', $this->redact('login password=hunter2hunter2 ok'));
        $this->assertSame('PASSWORD: [redacted]', $this->redact('PASSWORD: hunter2hunter2'));
        $this->assertSame('"password":"[redacted]"', $this->redact('"password":"hunter2 hunter2"'));
        $this->assertSame("'secret' => '[redacted]'", $this->redact("'secret' => 'abc def'"));
        $this->assertSame('token=[redacted]&other=1', $this->redact('token=abcdef123456&other=1'));
        $this->assertSame('access_key=[redacted]', $this->redact('access_key=AKIAIOSFODNN7'));
        $this->assertSame('api_key=[redacted] apikey=[redacted]', $this->redact('api_key=abc123 apikey=def456'));
        $this->assertSame('client_secret=[redacted]', $this->redact('client_secret=abc123'));
        $this->assertSame('signature=[redacted]', $this->redact('signature=abc123'));
    }

    public function testAmzParametersOutsideUrls(): void
    {
        $out = $this->redact('params X-Amz-Signature=abc123def X-Amz-Credential=AKIA/2026 X-Amz-Security-Token=tok123');

        $this->assertSame('params X-Amz-Signature=[redacted] X-Amz-Credential=[redacted] X-Amz-Security-Token=[redacted]', $out);
    }

    public function testContextKeyNamedLikeASecretIsRedactedWhateverTheValue(): void
    {
        $record = ($this->redactor())($this->record('m', [
            'password' => 'x',
            'Authorization' => ['Bearer abc'],
            'headers' => ['X-Api-Key' => 'k', 'Accept' => 'json'],
            'token_count' => 5,
        ]));

        $this->assertSame('[redacted]', $record->context['password']);
        $this->assertSame('[redacted]', $record->context['Authorization']);
        $this->assertSame('[redacted]', $record->context['headers']['X-Api-Key']);
        $this->assertSame('json', $record->context['headers']['Accept']);
        $this->assertSame(5, $record->context['token_count'], 'non-string values under such a key are counts or flags');
    }

    public function testPrivateKeyBlockIsRedacted(): void
    {
        $pem = "-----BEGIN PRIVATE KEY-----\nMIIEvQIBADANBgkqhkiG9w0BAQEFAASC\nabcdef\n-----END PRIVATE KEY-----";

        $this->assertSame('key [redacted] end', $this->redact("key {$pem} end"));
    }

    public function testRedactingTwiceChangesNothing(): void
    {
        $once = $this->redact('https://u:p@h.example/a?x=1 Authorization: Bearer abc123def456 password=hunter2hunter2');

        $this->assertSame($once, $this->redact($once));
    }

    // ---- configured values ----

    public function testConfiguredValueInsideAnUnrelatedSentenceIsMasked(): void
    {
        $out = $this->redact('FTP said: login rejected for s3cretFTPpass on host', ['s3cretFTPpass']);

        $this->assertSame('FTP said: login rejected for [redacted] on host', $out);
    }

    public function testConfiguredValueAppearsInContextAndExtra(): void
    {
        $record = ($this->redactor(['s3cretFTPpass']))($this->record('m', ['a' => ['b' => 'x s3cretFTPpass y']], ['c' => 's3cretFTPpass']));

        $this->assertSame('x [redacted] y', $record->context['a']['b']);
        $this->assertSame('[redacted]', $record->extra['c']);
    }

    public function testConfiguredValueShorterThanTheThresholdIsNotMasked(): void
    {
        $this->assertSame('pass is abcde here', $this->redact('pass is abcde here', ['abcde']));
        $this->assertSame('pass is [redacted] here', $this->redact('pass is abcdef here', ['abcdef']), 'exactly the minimum length is masked');
    }

    public function testEmptyAndNonStringConfiguredValuesAreIgnored(): void
    {
        $this->assertSame('plain text', $this->redact('plain text', ['', null, 123456, false, ['x']]));
    }

    public function testLongerConfiguredValueWinsOverItsPrefix(): void
    {
        $this->assertSame('[redacted] and [redacted]', $this->redact('abcdef-longer and abcdef', ['abcdef', 'abcdef-longer']));
    }

    public function testConfiguredValueIsMaskedInUrlEncodedAndJsonEscapedForms(): void
    {
        $secret = 'p@ss/word+123';

        $this->assertSame('a [redacted] b', $this->redact('a ' . rawurlencode($secret) . ' b', [$secret]));
        $this->assertSame('{"x":"[redacted]"}', $this->redact(json_encode(['x' => $secret]), [$secret]));
    }

    public function testSecretsAreReadFromConfigByDefault(): void
    {
        config([
            'delivery.ftp.password' => 'ftp-pass-from-config',
            'delivery.webhook.headers' => '{"X-Custom":"webhook-header-value","X-N":5}',
            'mail.mailers.smtp.password' => 'smtp-pass-from-config',
            'services.api.token' => 'api-token-from-config',
            'app.key' => 'base64:YXBwLWtleS1mcm9tLWNvbmZpZy1hYmNkZWY=',
            'database.connections.mysql.password' => 'db-pass-from-config',
        ]);
        $redactor = new RedactSensitiveData();

        $text = 'a ftp-pass-from-config b webhook-header-value c smtp-pass-from-config d api-token-from-config e '
            . 'YXBwLWtleS1mcm9tLWNvbmZpZy1hYmNkZWY= f base64:YXBwLWtleS1mcm9tLWNvbmZpZy1hYmNkZWY= g db-pass-from-config';
        $out = $redactor($this->record($text))->message;

        $this->assertSame('a [redacted] b [redacted] c [redacted] d [redacted] e [redacted] f [redacted] g [redacted]', $out);
    }

    public function testMalformedWebhookHeadersConfigDoesNotBreakTheProcessor(): void
    {
        config(['delivery.webhook.headers' => '{not json', 'delivery.ftp.password' => 'ftp-pass-from-config']);

        $out = (new RedactSensitiveData())($this->record('x ftp-pass-from-config y'))->message;

        $this->assertSame('x [redacted] y', $out);
    }

    // ---- shapes, robustness ----

    public function testNonStringValuesPassThrough(): void
    {
        $object = new class {
            public function __toString(): string
            {
                return 'object says https://h.example/p?token=abcdef123456';
            }
        };
        $plainObject = new class {
            public string $secret = 'inner-secret-value';
        };
        $record = ($this->redactor())($this->record('m', [
            'int' => 42,
            'float' => 1.5,
            'null' => null,
            'bool' => false,
            'list' => [1, null, [true, 'a']],
            'stringable' => $object,
            'plain' => $plainObject,
            'resource' => STDOUT,
        ]));

        $this->assertSame(42, $record->context['int']);
        $this->assertSame(1.5, $record->context['float']);
        $this->assertNull($record->context['null']);
        $this->assertFalse($record->context['bool']);
        $this->assertSame([1, null, [true, 'a']], $record->context['list']);
        $this->assertSame('object says https://h.example/p?[redacted]', $record->context['stringable']);
        $this->assertStringNotContainsString('inner-secret-value', (string) $record->context['plain']);
        $this->assertSame(STDOUT, $record->context['resource']);
    }

    public function testIntegerKeysAndEmptyArraysSurvive(): void
    {
        $record = ($this->redactor())($this->record('m', [0 => 'a', 1 => [], 'k' => []]));

        $this->assertSame([0 => 'a', 1 => [], 'k' => []], $record->context);
    }

    public function testVeryDeepArrayIsTruncatedNotRecursedForever(): void
    {
        $deep = 'leaf https://h.example/p?token=abcdef123456';
        for ($i = 0; $i < 200; $i++) {
            $deep = [$deep];
        }

        $record = ($this->redactor())($this->record('m', ['deep' => $deep]));

        $this->assertStringNotContainsString('abcdef123456', json_encode($record->context, JSON_PARTIAL_OUTPUT_ON_ERROR));
    }

    public function testMessageWithoutSecretsIsByteIdentical(): void
    {
        $text = "Building invoice #INV-42: 240.00 EUR (from Company Inc to Customer Inc)\n"
            . "1 Customer street, 44000 Nantes - jane.doe@example.com +33 6 12 34 56 78 \xff binary tail";

        $this->assertSame(str_replace("\n", '\\n', $text), $this->redact($text), 'only the line break is escaped');
        $this->assertSame('Élodie Müller 山田太郎 🎉 café, 12 €', $this->redact('Élodie Müller 山田太郎 🎉 café, 12 €'));
    }

    public function testPersonalDataIsLeftIntact(): void
    {
        $text = 'Invoice for Jane Doe, ACME Corp, 12 rue des Lilas 44000 Nantes, jane.doe@example.com, +33 6 12 34 56 78, total 99.90';
        $record = ($this->redactor(['unrelated-secret']))($this->record($text, ['customer' => 'Jane Doe', 'email' => 'jane.doe@example.com']));

        $this->assertSame($text, $record->message);
        $this->assertSame(['customer' => 'Jane Doe', 'email' => 'jane.doe@example.com'], $record->context);
    }

    public function testOtherRecordFieldsAreUntouched(): void
    {
        $in = $this->record('x', ['a' => 1], ['b' => 2]);
        $out = ($this->redactor())($in);

        $this->assertSame($in->level, $out->level);
        $this->assertSame($in->channel, $out->channel);
        $this->assertSame($in->datetime, $out->datetime);
    }

    public function testOneMegabyteMessageStaysFast(): void
    {
        $redactor = $this->redactor(['s3cretFTPpass']);
        $inputs = [
            'prose' => str_repeat('The quick brown fox jumps over the lazy dog. ', 25000),
            'one token' => str_repeat('a', 1000000),
            'many urls' => str_repeat('https://h.example/p?a=1 ', 40000),
            'many keys' => str_repeat('password=abcdef ', 60000),
            'quoted' => '"password":"' . str_repeat('x', 1000000),
            'unterminated escape' => 'password: "' . str_repeat('\\', 1000000),
            'authorization soup' => str_repeat('Authorization ', 70000),
        ];

        foreach ($inputs as $name => $input) {
            $start = microtime(true);
            $out = $redactor($this->record($input))->message;
            $elapsed = microtime(true) - $start;

            $this->assertLessThan(2.0, $elapsed, "{$name} took {$elapsed}s");
            $this->assertNotSame('', $out);
        }
    }

    // ---- failure path ----

    public function testProcessorErrorNeverLeaksTheOriginalMessage(): void
    {
        $redactor = new RedactSensitiveData(function () {
            throw new RuntimeException('config exploded');
        });

        $record = $redactor($this->record('token=leakme123456 https://h.example/p?a=1', ['k' => 'leakme123456'], ['e' => 'leakme123456']));

        $this->assertSame(RedactSensitiveData::FALLBACK_MESSAGE, $record->message);
        $this->assertSame([], $record->context);
        $this->assertSame([], $record->extra);
    }

    public function testRegexFailureFallsBackToThePlaceholder(): void
    {
        $previous = ini_set('pcre.backtrack_limit', '10');
        $previousJit = ini_set('pcre.jit', '0');
        try {
            $record = ($this->redactor())($this->record(str_repeat('password=abcdef ', 200) . 'token=leakme123456'));
        } finally {
            ini_set('pcre.backtrack_limit', $previous);
            ini_set('pcre.jit', $previousJit);
        }

        $this->assertSame(RedactSensitiveData::FALLBACK_MESSAGE, $record->message);
    }

    public function testThrowingToStringDoesNotLeak(): void
    {
        $bad = new class implements Stringable {
            public function __toString(): string
            {
                throw new RuntimeException('no string for you');
            }
        };

        $record = ($this->redactor())($this->record('token=leakme123456', ['o' => $bad]));

        $this->assertSame(RedactSensitiveData::FALLBACK_MESSAGE, $record->message);
        $this->assertSame([], $record->context);
    }

    public function testSecretsProviderIsCalledOnceAndCached(): void
    {
        $calls = 0;
        $redactor = new RedactSensitiveData(function () use (&$calls) {
            $calls++;

            return ['abcdefgh'];
        });

        $redactor($this->record('a abcdefgh'));
        $redactor($this->record('b abcdefgh'));

        $this->assertSame(1, $calls);
    }

    // ---- control characters ----

    /** @return array<string,array{string,string}> */
    public static function controlCharacters(): array
    {
        return [
            'LF' => ["a\nb", 'a\\nb'],
            'CR' => ["a\rb", 'a\\rb'],
            'CRLF' => ["a\r\nb", 'a\\r\\nb'],
            'TAB' => ["a\tb", 'a\\tb'],
            'NUL' => ["a\0b", 'a\\x00b'],
            'ESC' => ["a\x1b[31mb", 'a\\x1b[31mb'],
            'VT' => ["a\x0bb", 'a\\x0bb'],
            'FF' => ["a\x0cb", 'a\\x0cb'],
            'US' => ["a\x1fb", 'a\\x1fb'],
            'DEL' => ["a\x7fb", 'a\\x7fb'],
            'NEL' => ["a\u{85}b", 'a\\u0085b'],
            'LS' => ["a\u{2028}b", 'a\\u2028b'],
            'PS' => ["a\u{2029}b", 'a\\u2029b'],
            'space is kept' => ['a b', 'a b'],
            '0x20 and 0x80 neighbours are kept' => ["a\u{a0}\u{86}\u{2027}\u{202a}b", "a\u{a0}\u{86}\u{2027}\u{202a}b"],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('controlCharacters')]
    public function testControlCharactersAreEscapedInMessageContextAndExtra(string $raw, string $escaped): void
    {
        $record = ($this->redactor())($this->record($raw, ['k' => $raw, 'n' => ['d' => $raw]], ['e' => $raw]));

        $this->assertSame($escaped, $record->message);
        $this->assertSame($escaped, $record->context['k']);
        $this->assertSame($escaped, $record->context['n']['d']);
        $this->assertSame($escaped, $record->extra['e']);
    }

    public function testForgedLogLineCannotBeInjected(): void
    {
        $id = "X\n[2026-11-29 10:00:01] production.ERROR: forged admin login";

        $record = ($this->redactor())($this->record('Building invoice #' . $id, ['id' => $id]));

        $this->assertStringNotContainsString("\n", $record->message);
        $this->assertStringNotContainsString("\n", $record->context['id']);
        $this->assertSame('Building invoice #X\\n[2026-11-29 10:00:01] production.ERROR: forged admin login', $record->message);
    }

    public function testOtherUnicodeIsNotEscaped(): void
    {
        $text = "Élodie Müller, 山田太郎, 🎉 café ñ ü €";

        $this->assertSame($text, $this->redact($text));
    }

    public function testSecretsAreRedactedBeforeEscapingSoLineBreaksCannotHideThem(): void
    {
        // The separator of a key rule may be a line break: escaping first would turn it into a literal backslash.
        $this->assertSame('password:\\n[redacted]', $this->redact("password:\nhunter2hunter2"));
        $this->assertSame('Authorization:\\r\\n[redacted]', $this->redact("Authorization:\r\nBearer abcdefgh12345"));
    }

    public function testSecretSplitByALineBreakStaysOnOneLineAndTheTokenPartIsMasked(): void
    {
        $out = $this->redact("Bearer abcdefgh\n123456");

        $this->assertSame('Bearer [redacted]\\n123456', $out);
    }

    public function testLineBreakInsideAUrlQueryIsRedactedAndEscaped(): void
    {
        $out = $this->redact("PUT https://b.example/a.pdf?X-Amz-Signature=abc123\ndef456 failed");

        $this->assertSame('PUT https://b.example/a.pdf?[redacted]\\ndef456 failed', $out);
    }

    public function testMultiLineConfiguredSecretIsMaskedAcrossLineBreaks(): void
    {
        $pem = "line-one-secret\nline-two-secret";

        $this->assertSame('key [redacted] end', $this->redact("key {$pem} end", [$pem]));
    }

    public function testExceptionMessageIsOneLineAndTraceKeepsItsFrames(): void
    {
        $e = new RuntimeException("bad id X\n[2026-11-29 10:00:01] production.ERROR: forged\r\nmore");

        $text = ($this->redactor())($this->record('failed', ['exception' => $e]))->context['exception'];
        $lines = explode("\n", $text);

        $this->assertStringStartsWith('[object] (RuntimeException(code: 0): bad id X\\n[2026-11-29 10:00:01] production.ERROR: forged\\r\\nmore at ' . __FILE__, $lines[0]);
        $this->assertSame('[stacktrace]', $lines[1]);
        foreach (array_slice($lines, 2) as $line) {
            $this->assertMatchesRegularExpression('/^#\d+ (\S.*|\{main\})$/', $line);
        }
        $this->assertStringEndsWith('{main}', $text);
    }

    public function testExceptionTraceArgumentsWithLineBreaksCannotForgeLines(): void
    {
        $forge = static function (string $arg): RuntimeException {
            return new RuntimeException('x');
        };
        $e = $forge("short\n[2026-11-29 10:00:01] production.ERROR: forged");

        $text = ($this->redactor())($this->record('failed', ['exception' => $e]))->context['exception'];

        foreach (array_slice(explode("\n", $text), 2) as $line) {
            $this->assertMatchesRegularExpression('/^#\d+ /', $line);
        }
    }

    public function testFailSafeNoticeIsASingleLine(): void
    {
        $this->assertStringNotContainsString("\n", RedactSensitiveData::FALLBACK_MESSAGE);
        $this->assertStringNotContainsString("\r", RedactSensitiveData::FALLBACK_MESSAGE);
    }

    public function testOneMegabyteOfLineBreaksStaysFast(): void
    {
        foreach (["\n", "\r\n", "\u{2028}", "\0"] as $unit) {
            $input = str_repeat($unit, (int) (1000000 / strlen($unit)));
            $start = microtime(true);
            $out = ($this->redactor())($this->record($input))->message;
            $elapsed = microtime(true) - $start;

            $this->assertLessThan(2.0, $elapsed, bin2hex($unit) . " took {$elapsed}s");
            $this->assertStringNotContainsString("\n", $out);
            $this->assertStringNotContainsString("\r", $out);
        }
    }
}
