<?php

namespace App\Logging;

use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;
use RuntimeException;
use Stringable;
use Throwable;

/**
 * Monolog processor masking secrets in the message, the context and the extra data of every log record.
 *
 * Covered: URL userinfo, queries and fragments (presigned URLs), Zapier hook URLs, Authorization
 * and API key style headers, `password=`, `token=`... assignments, private key blocks, and the
 * secret values found in the application configuration. Personal data is not touched.
 *
 * Control characters (line breaks, TAB, NUL, DEL, NEL, U+2028/U+2029) in any string are replaced by
 * visible escapes, so a caller-controlled value cannot forge a second log line: Laravel's line
 * formatter lets inline line breaks through. Secrets are redacted first, because a line break can be
 * the separator of a `password:` rule or part of a multi-line secret.
 *
 * Throwables found in the context are replaced by a text in Monolog's own layout, because a
 * formatter prints a Throwable after the processors ran, from the original message. Only its
 * stack frames span several lines.
 *
 * The processor never throws and never returns the original text when it fails.
 */
class RedactSensitiveData implements ProcessorInterface
{
    public const REDACTED = '[redacted]';

    /** Shown instead of the whole record when redaction itself fails: the original could still hold a secret. */
    public const FALLBACK_MESSAGE = '[log record withheld: redaction failed]';

    /** Marks a removed query string, so a reader sees that the URL had one. */
    private const REDACTED_QUERY = '?[redacted]';

    private const REDACTED_FRAGMENT = '#[redacted]';

    /** Zapier hook URLs carry their secret in the path: only this prefix is safe to keep. */
    private const ZAPIER_HOST = 'hooks.zapier.com';
    private const ZAPIER_PATH_PREFIX = '/hooks/catch/';
    private const ZAPIER_REDACTED_URL = 'https://hooks.zapier.com/hooks/catch/[redacted]';

    /** Shorter configured values (a port, "true", "root") would mask ordinary words in every log line. */
    private const MIN_SECRET_LENGTH = 6;

    /** Bounds the recursion on cyclic or absurdly nested context arrays. */
    private const MAX_DEPTH = 12;
    private const TRUNCATED = '[truncated]';

    /** Bounds the walk over a chain of previous exceptions. */
    private const MAX_EXCEPTION_CHAIN = 10;

    /** Bounds the name around a keyword and the run of blanks, so a regex cannot go quadratic on one huge token. */
    private const KEY_AFFIX_MAX = 40;

    /** Config entries holding a secret. Values shorter than MIN_SECRET_LENGTH are ignored. */
    private const SECRET_CONFIG_KEYS = [
        'app.key',
        'services.api.token',
        'services.pdf_sign.key',
        'services.pdf_sign.key_passphrase',
        'delivery.ftp.password',
        'delivery.zapier.zap_url',
        'mail.mailers.smtp.password',
        'mail.mailers.smtp.url',
        'filesystems.disks.s3.key',
        'filesystems.disks.s3.secret',
    ];

    /** Keywords turning a name into a secret holder: `X-Api-Key`, `client_secret`, `X-Amz-Security-Token`... */
    private const SECRET_KEYWORDS = 'password|passwd|secret|token|signature|x-amz-credential|api[_-]?key|access[_-]?key|authorization';

    /** Authorization schemes whose value is a credential, matched ahead of the token itself. */
    private const AUTH_SCHEMES = 'bearer|basic|digest|negotiate|token';

    private const PEM_PATTERN = '~-----BEGIN [A-Z ]*PRIVATE KEY-----.*?-----END [A-Z ]*PRIVATE KEY-----~s';

    /** An http(s) or ftp URL, in plain or JSON-escaped (`https:\/\/`) form, up to the next blank or quote. */
    private const URL_PATTERN = '~\b(?:https?|ftps?|sftp):(?:\\\\?/){2}[^\s"\'<>]++~i';

    /** Userinfo of any other scheme (`smtp://user:pass@host`, `mysql://...`). */
    private const USERINFO_PATTERN = '~\b([a-z][a-z0-9+.-]{0,15}://)[^\s/?\#"\'<>]*@~i';

    /** `Bearer <token>`; the minimum length keeps prose ("bearer bonds") out. */
    private const BEARER_PATTERN = '~\b(Bearer)\s+[A-Za-z0-9._\~+/=-]{8,}~i';

    /** `Basic <base64>`; the lookahead wants a digit, a symbol or an inner capital, so "Basic Information" stays. */
    private const BASIC_PATTERN = '~\b((?i:basic))\s+(?=[A-Za-z0-9+/]{0,200}(?:[0-9+/=]|[A-Za-z][A-Z]))[A-Za-z0-9+/]{8,}={0,2}~';

    /** Cheap test run on every string: clean text skips the escaping. */
    private const CONTROL_PATTERN = '~[\x00-\x1F\x7F]|\xC2\x85|\xE2\x80[\xA8\xA9]~';

    /** Control character => visible escape. NEL, LS and PS are UTF-8 sequences, hence the string keys. */
    private const CONTROL_ESCAPES = ["\r" => '\\r', "\n" => '\\n', "\t" => '\\t', "\u{85}" => '\\u0085', "\u{2028}" => '\\u2028', "\u{2029}" => '\\u2029'];

    private ?array $controlEscapes = null;

    private ?string $keyAssignmentPattern = null;
    private ?string $keyNamePattern = null;

    /** @var array<string,string>|null secret value => replacement, built on the first record */
    private ?array $replacements = null;

    /** @var callable(): array */
    private $secretsProvider;

    /**
     * @param (callable(): array)|null $secretsProvider Returns the secret values to mask; defaults to the application configuration.
     */
    public function __construct(?callable $secretsProvider = null)
    {
        $this->secretsProvider = $secretsProvider ?? [self::class, 'secretsFromConfig'];
    }

    public function __invoke(LogRecord $record): LogRecord
    {
        try {
            return $record->with(
                message: $this->redactString($record->message),
                context: $this->redactArray($record->context, 0),
                extra: $this->redactArray($record->extra, 0),
            );
        } catch (Throwable) {
            return new LogRecord($record->datetime, $record->channel, $record->level, self::FALLBACK_MESSAGE);
        }
    }

    private function redactValue(mixed $value, int $depth): mixed
    {
        if (is_string($value)) {
            return $this->redactString($value);
        }
        if (is_array($value)) {
            return $this->redactArray($value, $depth);
        }
        if ($value instanceof Throwable) {
            return $this->describeThrowable($value);
        }
        if ($value instanceof Stringable) {
            return $this->redactString((string) $value);
        }
        if (is_object($value)) {
            // Public properties could hold anything: log the type only.
            return '[object ' . get_debug_type($value) . ']';
        }

        return $value;
    }

    private function redactArray(array $values, int $depth): array
    {
        if ($depth >= self::MAX_DEPTH) {
            return [self::TRUNCATED];
        }

        $redacted = [];
        foreach ($values as $key => $value) {
            // `['password' => ...]` and header maps: the name alone tells the value is a secret.
            if (is_string($key) && (is_string($value) || is_array($value)) && $this->isSecretName($key)) {
                $redacted[$key] = self::REDACTED;
                continue;
            }
            $redacted[$key] = $this->redactValue($value, $depth + 1);
        }

        return $redacted;
    }

    /** Redacts secrets, then escapes control characters. */
    private function redactString(string $text): string
    {
        return $this->escapeControlCharacters($this->redactSecrets($text));
    }

    private function escapeControlCharacters(string $text): string
    {
        if ($text === '' || preg_match(self::CONTROL_PATTERN, $text) !== 1) {
            return $text;
        }

        if ($this->controlEscapes === null) {
            $this->controlEscapes = self::CONTROL_ESCAPES;
            // Every other C0 control and DEL: \x00-style escape.
            foreach (array_merge(range(0, 0x1F), [0x7F]) as $code) {
                $this->controlEscapes[chr($code)] ??= sprintf('\\x%02x', $code);
            }
        }

        return strtr($text, $this->controlEscapes);
    }

    private function redactSecrets(string $text): string
    {
        if ($text === '') {
            return $text;
        }

        if (str_contains($text, '-----BEGIN ')) {
            $text = $this->replace(self::PEM_PATTERN, self::REDACTED, $text);
        }

        $text = strtr($text, $this->replacements());

        if (str_contains($text, '://') || str_contains($text, ':\\/\\/')) {
            $text = $this->replaceCallback(self::URL_PATTERN, fn (array $m) => $this->redactUrl($m[0]), $text);
            $text = $this->replace(self::USERINFO_PATTERN, '$1', $text);
        }

        $text = $this->replaceCallback($this->keyAssignmentPattern(), $this->redactAssignment(...), $text);

        if (stripos($text, 'bearer') !== false) {
            $text = $this->replace(self::BEARER_PATTERN, '$1 ' . self::REDACTED, $text);
        }
        if (stripos($text, 'basic') !== false) {
            $text = $this->replace(self::BASIC_PATTERN, '$1 ' . self::REDACTED, $text);
        }

        return $text;
    }

    /** Keeps scheme, host, port and path; drops userinfo, query and fragment. */
    private function redactUrl(string $url): string
    {
        // Trailing sentence punctuation is not part of the URL.
        $trailing = '';
        if (preg_match('~[.,;:!)}]+$~', $url, $m) === 1) {
            $trailing = $m[0];
            $url = substr($url, 0, -strlen($trailing));
        }

        $url = str_replace('\\/', '/', $url);
        $schemeEnd = strpos($url, '://') + 3;
        $scheme = substr($url, 0, $schemeEnd);
        $rest = substr($url, $schemeEnd);

        $authorityLength = strcspn($rest, '/?#');
        $authority = substr($rest, 0, $authorityLength);
        $tail = substr($rest, $authorityLength);

        $at = strrpos($authority, '@');
        if ($at !== false) {
            $authority = substr($authority, $at + 1);
        }

        $pathLength = strcspn($tail, '?#');
        $path = substr($tail, 0, $pathLength);
        $suffix = substr($tail, $pathLength);

        $host = strtolower(explode(':', $authority)[0]);
        if ($host === self::ZAPIER_HOST && stripos($path, self::ZAPIER_PATH_PREFIX) === 0) {
            return self::ZAPIER_REDACTED_URL . $trailing;
        }

        $marker = $suffix === '' ? '' : ($suffix[0] === '?' ? self::REDACTED_QUERY : self::REDACTED_FRAGMENT);

        return $scheme . $authority . $path . $marker . $trailing;
    }

    /**
     * Pattern for `name=value`, `name: value`, `name => value` and JSON `"name":"value"`, also JSON-escaped.
     * The value is a quoted string, or a run up to the next blank, comma, semicolon, ampersand or quote;
     * an authorization scheme ("Bearer ") belongs to the value.
     */
    private function keyAssignmentPattern(): string
    {
        $affix = self::KEY_AFFIX_MAX;

        return $this->keyAssignmentPattern ??= '~(?<key>(?<![\w.-])[\w.-]{0,' . $affix . '}?(?:' . self::SECRET_KEYWORDS . ')[\w.-]{0,' . $affix . '})'
            . '(?<sep>(?:\\\\?["\'\]])?\s*(?:=>|[:=])\s*)'
            . '(?:(?<quoted>"(?:[^"\\\\]++|\\\\.)*+"|\'(?:[^\'\\\\]++|\\\\.)*+\')'
            . '|(?<open>\\\\?["\'])?(?<bare>(?:(?:' . self::AUTH_SCHEMES . ')\s+)?[^\s,;&"\'\\\\}]++))~i';
    }

    private function redactAssignment(array $m): string
    {
        if ($m['quoted'] !== null) {
            $quote = $m['quoted'][0];

            return $m['key'] . $m['sep'] . $quote . self::REDACTED . $quote;
        }

        return $m['key'] . $m['sep'] . ($m['open'] ?? '') . self::REDACTED;
    }

    private function isSecretName(string $name): bool
    {
        $this->keyNamePattern ??= '~^[\w.-]{0,' . self::KEY_AFFIX_MAX . '}?(?:' . self::SECRET_KEYWORDS . ')[\w.-]{0,' . self::KEY_AFFIX_MAX . '}$~i';

        return preg_match($this->keyNamePattern, $name) === 1;
    }

    /**
     * Text of a Throwable chain in Monolog's layout, so the log file reads as usual. The first line
     * of each exception is escaped, the stack frames are rebuilt without arguments: they can hold
     * anything, and they are the only lines allowed after the first one.
     */
    private function describeThrowable(Throwable $e): string
    {
        $parts = [];
        for ($i = 0; $e !== null && $i < self::MAX_EXCEPTION_CHAIN; $i++, $e = $e->getPrevious()) {
            $frames = [];
            foreach ($e->getTrace() as $n => $frame) {
                $call = ($frame['class'] ?? '') . ($frame['type'] ?? '') . ($frame['function'] ?? '');
                $frames[] = $this->redactString(sprintf('#%d %s(%s): %s()', $n, $frame['file'] ?? '[internal function]', $frame['line'] ?? '', $call));
            }
            $frames[] = sprintf('#%d {main}', count($frames));

            $parts[] = $this->redactString(sprintf(
                '[object] (%s(code: %s): %s at %s:%d)',
                get_class($e),
                $e->getCode(),
                $e->getMessage(),
                $e->getFile(),
                $e->getLine(),
            )) . "\n[stacktrace]\n" . implode("\n", $frames);
        }

        return implode("\n\nNext ", $parts);
    }

    /** @return array<string,string> */
    private function replacements(): array
    {
        if ($this->replacements !== null) {
            return $this->replacements;
        }

        $replacements = [];
        foreach (($this->secretsProvider)() as $secret) {
            if (!is_string($secret) || strlen($secret) < self::MIN_SECRET_LENGTH) {
                continue;
            }
            // The same secret reaches a log line as is, URL-encoded or JSON-escaped.
            $variants = [$secret, rawurlencode($secret), urlencode($secret), substr(json_encode($secret, JSON_PARTIAL_OUTPUT_ON_ERROR), 1, -1)];
            if (str_starts_with($secret, 'base64:')) {
                $variants[] = substr($secret, strlen('base64:'));
            }
            foreach ($variants as $variant) {
                if ($variant !== '' && $variant !== self::REDACTED) {
                    $replacements[$variant] = self::REDACTED;
                }
            }
        }

        return $this->replacements = $replacements;
    }

    /** @return list<mixed> */
    public static function secretsFromConfig(): array
    {
        $secrets = array_map(fn (string $key) => config($key), self::SECRET_CONFIG_KEYS);

        foreach ((array) config('database.connections', []) as $connection) {
            if (is_array($connection)) {
                $secrets[] = $connection['password'] ?? null;
                $secrets[] = $connection['url'] ?? null;
            }
        }

        // DELIVERY_WEBHOOK_HEADERS is a JSON object of header => value (Authorization, API keys...).
        $headers = config('delivery.webhook.headers');
        if (is_string($headers)) {
            $headers = json_decode($headers, true);
        }
        if (is_array($headers)) {
            array_walk_recursive($headers, function ($value) use (&$secrets) {
                $secrets[] = $value;
            });
        }

        return $secrets;
    }

    private function replace(string $pattern, string $replacement, string $text): string
    {
        return $this->checked(preg_replace($pattern, $replacement, $text));
    }

    private function replaceCallback(string $pattern, callable $callback, string $text): string
    {
        return $this->checked(preg_replace_callback($pattern, $callback, $text, -1, $count, PREG_UNMATCHED_AS_NULL));
    }

    /** A failed regex (backtrack or JIT limit) returns null: treat it as a redaction failure. */
    private function checked(?string $result): string
    {
        if ($result === null) {
            throw new RuntimeException('Log redaction failed: ' . preg_last_error_msg());
        }

        return $result;
    }
}
