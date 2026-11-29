<?php

namespace App\Rules;

use App\Helpers\HostNotAllowed;
use App\Helpers\PublicHost;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * An http(s) URL whose host resolves only to public addresses (see PublicHost). Delivery checks
 * the host again and pins the connection, so this rule only turns an obvious refusal into a 422.
 */
class PublicUrl implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        try {
            app(PublicHost::class)->curlOptionsFor((string) $value);
        } catch (HostNotAllowed) {
            $fail('The :attribute host must resolve to a public address.');
        }
    }
}
