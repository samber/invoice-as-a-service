<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Requires `Authorization: Bearer <token>` when the API_TOKEN environment variable is set.
 * Unset, empty or whitespace-only leaves the API open.
 *
 * The token is only read from the Authorization header, never from the query string, the body
 * or a cookie, so it does not end up in URLs or access logs. Nothing here logs the header.
 */
class RequireApiToken
{
    // Filled from API_TOKEN in config/services.php. Read per request, so `config:cache` works
    // and tests can change it.
    private const CONFIG_KEY = 'services.api.token';

    // RFC 6750 scheme. Auth schemes are case-insensitive (RFC 9110 section 11.1). Anchored at the
    // start so another scheme followed by "Bearer" (e.g. "Basic Bearer x") does not match.
    private const BEARER_PATTERN = '/^\s*Bearer\s+(.+?)\s*$/i';

    // Both sides are hashed before hash_equals: equal-length inputs, so the comparison time does
    // not depend on the length of the expected token.
    private const HASH_ALGORITHM = 'sha256';

    // Same {"message": ...} shape as the framework's own JSON errors (404, 429).
    private const UNAUTHENTICATED_MESSAGE = 'Unauthenticated.';

    public function handle(Request $request, Closure $next): Response
    {
        $expected = trim((string) config(self::CONFIG_KEY));
        if ($expected === '') {
            return $next($request);
        }

        $given = $this->bearerToken($request);
        if ($given === null || !hash_equals(hash(self::HASH_ALGORITHM, $expected), hash(self::HASH_ALGORITHM, $given))) {
            return response()->json(
                ['message' => self::UNAUTHENTICATED_MESSAGE],
                Response::HTTP_UNAUTHORIZED,
                ['WWW-Authenticate' => 'Bearer'],
            );
        }

        return $next($request);
    }

    private function bearerToken(Request $request): ?string
    {
        $header = (string) $request->headers->get('Authorization', '');

        return preg_match(self::BEARER_PATTERN, $header, $matches) === 1 ? $matches[1] : null;
    }
}
