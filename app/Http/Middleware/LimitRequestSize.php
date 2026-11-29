<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Rejects requests whose declared body size is above MAX_BODY_BYTES with HTTP 413, before the
 * body is parsed. Only the Content-Length header is read: a body sent without it (chunked
 * transfer) is not measured here and is left to the web server and PHP `post_max_size`.
 */
class LimitRequestSize
{
    // An invoice with the maximum item count and a maximum-size logo is well under 4 MB.
    public const MAX_BODY_BYTES = 4 * 1024 * 1024;

    // Same {"message": ...} shape as the framework's own JSON errors (404, 429).
    private const TOO_LARGE_MESSAGE = 'Request body too large.';

    public function handle(Request $request, Closure $next): Response
    {
        $length = (string) $request->headers->get('Content-Length', '');

        if (ctype_digit($length) && (int) $length > self::MAX_BODY_BYTES) {
            return response()->json(
                ['message' => self::TOO_LARGE_MESSAGE],
                Response::HTTP_REQUEST_ENTITY_TOO_LARGE,
            );
        }

        return $next($request);
    }
}
