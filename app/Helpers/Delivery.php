<?php

namespace App\Helpers;

/**
 * Resolves delivery settings from the instance configuration (config/delivery.php, DELIVERY_* env vars)
 * and the request body.
 */
class Delivery
{
    const CHANNELS = ['s3', 'ftp', 'webhook', 'zapier', 'email'];

    // Casts applied to env strings so the request validator sees the same types as a JSON body.
    const INTEGER_KEYS = ['ftp' => ['port']];
    const BOOLEAN_KEYS = ['ftp' => ['ssl', 'passive']];
    const LIST_KEYS = ['email' => ['cc', 'bcc']];

    // Fields that choose where a channel delivers. Env values (FTP login, webhook headers, recipients)
    // belong to the env destination: once the body picks its own destination, none of them apply.
    const DESTINATION_KEYS = [
        'ftp' => ['host', 'port', 'path'],
        'webhook' => ['url'],
        'zapier' => ['zap_url'],
        'email' => ['to', 'cc', 'bcc'],
    ];

    // The field whose presence makes a channel run (InvoiceController::generate checks the same fields).
    const KEY_FIELDS = ['ftp' => 'host', 'webhook' => 'url', 'zapier' => 'zap_url', 'email' => 'to'];

    public static function perRequestEnabled(): bool
    {
        return (bool) config('delivery.per_request_enabled');
    }

    /**
     * Names of the delivery channels the request body carries a value for.
     * Only null means absent: a channel holding a non-null field counts however empty or falsy the field
     * is (`{"email": {"bcc": []}}` would replace the env recipients). An empty channel object and a channel
     * holding only null fields (`{"s3": {"presigned_url": null}}`) are not carried.
     */
    public static function channelsInBody(array $data): array
    {
        return array_values(array_filter(self::CHANNELS, function ($channel) use ($data) {
            $value = $data[$channel] ?? null;
            if ($value === null) {
                return false;
            }

            return !is_array($value) || array_filter($value, fn ($v) => $v !== null) !== [];
        }));
    }

    /**
     * Errors keyed by channel for the channels whose body value is neither an object nor null.
     * JSON `{}` and `[]` both decode to an empty array: they count as an empty object.
     */
    public static function nonObjectChannelErrors(array $data): array
    {
        $errors = [];
        foreach (self::CHANNELS as $channel) {
            $value = $data[$channel] ?? null;
            if ($value !== null && (!is_array($value) || ($value !== [] && array_is_list($value)))) {
                $errors[$channel] = ["The {$channel} field must be an object."];
            }
        }

        return $errors;
    }

    /**
     * Errors for a request body that would leave an env-configured destination undelivered.
     * A body that sets a destination field replaces the env channel (see withDefaults), so the merged
     * channel must hold its own key field; otherwise neither the env nor the body destination runs.
     * The body also cannot turn off TLS on the env FTP server, which would send the env login in clear.
     *
     * @param array $data   the request body
     * @param array $merged withDefaults($data)
     */
    public static function envDeliveryErrors(array $data, array $merged): array
    {
        $errors = [];
        foreach (self::KEY_FIELDS as $channel => $key) {
            if (self::isEmpty(self::envDefaults($channel)[$key] ?? null)) {
                continue;
            }
            $value = is_array($merged[$channel] ?? null) ? ($merged[$channel][$key] ?? null) : null;
            if (self::isEmpty($value)) {
                $errors["{$channel}.{$key}"] = ["The {$channel}.{$key} field is required: the request body sets other {$channel} destination fields, which replace the instance {$channel} destination."];
            }
        }

        $ftp = is_array($data['ftp'] ?? null) ? $data['ftp'] : [];
        $bodySetsFtpDestination = array_intersect_key(array_filter($ftp, fn ($v) => $v !== null), array_flip(self::DESTINATION_KEYS['ftp'])) !== [];
        if (!$bodySetsFtpDestination && ($ftp['ssl'] ?? null) === false && (self::envDefaults('ftp')['ssl'] ?? false) === true) {
            $errors['ftp.ssl'] = ['The ftp.ssl field cannot turn off TLS for the instance FTP server.'];
        }

        return $errors;
    }

    /**
     * Returns $data with, for each channel, the env defaults completed by the body fields.
     * A body field wins as a whole: lists and header maps are replaced, never appended.
     * Null body values are absent fields. Empty values ('', [], {}) of fields that are not
     * DESTINATION_KEYS are absent too, so they never erase an env value (env webhook headers...).
     * false and 0 are real values, and so are empty destination fields.
     * A body that sets a DESTINATION_KEYS field gets no env defaults for that channel, so it
     * must be complete on its own: missing required fields fail validation, and a channel
     * without its key field (`ftp.host`, `email.to`...) does not run (envDeliveryErrors rejects
     * that body when the env configures the channel).
     * Non-object channel values are left as they are: nonObjectChannelErrors reports them.
     */
    public static function withDefaults(array $data): array
    {
        foreach (self::CHANNELS as $channel) {
            $body = $data[$channel] ?? [];
            if (!is_array($body)) {
                continue;
            }

            $destinationKeys = self::DESTINATION_KEYS[$channel] ?? [];
            $body = array_filter(
                $body,
                fn ($v, $k) => $v !== null && (in_array($k, $destinationKeys, true) || !self::isEmpty($v)),
                ARRAY_FILTER_USE_BOTH,
            );
            // Computed even when unused, so malformed env values fail every request.
            $defaults = self::envDefaults($channel);
            $setsDestination = array_intersect_key($body, array_flip(self::DESTINATION_KEYS[$channel] ?? [])) !== [];

            $merged = $setsDestination ? $body : $body + $defaults;
            if ($merged !== []) {
                $data[$channel] = $merged;
            }
        }

        return $data;
    }

    private static function isEmpty(mixed $value): bool
    {
        return $value === null || $value === '' || $value === [];
    }

    private static function envDefaults(string $channel): array
    {
        $defaults = [];

        foreach ((array) config("delivery.{$channel}", []) as $key => $value) {
            if ($value === null || (is_string($value) && trim($value) === '')) {
                continue;
            }

            $defaults[$key] = self::cast($channel, $key, $value);
        }

        return array_filter($defaults, fn ($v) => $v !== []);
    }

    private static function cast(string $channel, string $key, mixed $value): mixed
    {
        if (in_array($key, self::INTEGER_KEYS[$channel] ?? [], true)) {
            // A non-numeric value stays a string so the validator reports it.
            return is_numeric($value) ? (int) $value : $value;
        }

        if (in_array($key, self::BOOLEAN_KEYS[$channel] ?? [], true)) {
            return is_bool($value) ? $value : filter_var($value, FILTER_VALIDATE_BOOLEAN);
        }

        if (in_array($key, self::LIST_KEYS[$channel] ?? [], true)) {
            return array_values(array_filter(array_map('trim', explode(',', (string) $value)), fn ($v) => $v !== ''));
        }

        if ($channel === 'webhook' && $key === 'headers') {
            return self::decodeHeaders($value);
        }

        return $value;
    }

    private static function decodeHeaders(mixed $value): array
    {
        $headers = is_array($value) ? $value : json_decode((string) $value, true);

        // An operator typo must fail every request loudly, not silently drop the auth header.
        if (!is_array($headers) || ($headers !== [] && array_is_list($headers))) {
            throw new \UnexpectedValueException('DELIVERY_WEBHOOK_HEADERS must be a JSON object, e.g. {"x-token":"secret"}');
        }

        return $headers;
    }
}
