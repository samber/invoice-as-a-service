<?php

namespace App\Rules;

use Illuminate\Contracts\Validation\Rule;

/**
 * Accepts only a plain http or https URL: `scheme://host[:port][/path][?query][#fragment]`.
 *
 * Deliberately stricter than `url` and `active_url`, which accept any scheme with a host
 * (`javascript://example.com/%0Aalert(1)`, `file://...`, `data://...`) and credentials in the URL.
 * When in doubt the rule refuses.
 *
 * - The scheme is `http` or `https`, case-insensitive. Scheme-less and protocol-relative values fail.
 * - The host is an ASCII hostname or IPv4 literal. Bracketed IPv6 literals and non-ASCII hosts fail:
 *   send internationalized hosts as punycode (`xn--...`). Percent-encoding is refused in the host,
 *   but stays allowed in path, query and fragment.
 * - The optional port is 1 to 65535.
 * - Credentials (`user@host`, `user:pass@host`) fail, because the part before the `@` reads as the
 *   destination to a person while the part after it is where the browser goes.
 * - Whitespace, control characters, invisible format characters and backslashes fail anywhere in
 *   the value, as does invalid UTF-8. Browsers treat a backslash as a slash.
 * - The rule does not resolve the host and does not limit the length: combine it with `active_url`
 *   and `max:` when needed.
 */
class HttpUrl implements Rule
{
    // Cc: control characters (NUL, CR, LF, TAB, DEL...). Z: space separators, including the no-break
    // space and the line/paragraph separators. Cf: zero-width and bidi override characters that make
    // a URL read differently from what it is. The backslash is matched explicitly.
    private const FORBIDDEN_CHARACTERS = '/[\p{Cc}\p{Cf}\p{Z}\\\\]/u';

    // Authority = everything between "//" and the first "/", "?" or "#". An "@" or "%" in it never
    // matches the host pattern below, which is what refuses credentials and encoded hosts.
    private const URL_PATTERN = '~^https?://(?<host>[A-Za-z0-9][A-Za-z0-9._-]*)(?::(?<port>[0-9]{1,5}))?(?:[/?#].*)?\z~is';

    private const MAX_PORT = 65535;

    public function passes($attribute, $value)
    {
        if (!is_string($value)) {
            return false;
        }

        // preg_match returns false on invalid UTF-8 with the /u flag: refuse, do not treat as "no match".
        if (preg_match(self::FORBIDDEN_CHARACTERS, $value) !== 0) {
            return false;
        }

        if (preg_match(self::URL_PATTERN, $value, $matches) !== 1) {
            return false;
        }

        if (isset($matches['port']) && $matches['port'] !== '') {
            $port = (int) $matches['port'];

            return $port >= 1 && $port <= self::MAX_PORT;
        }

        return true;
    }

    public function message()
    {
        return 'The :attribute must be a plain http or https URL without credentials.';
    }
}
