<?php

namespace App\Helpers;

/**
 * Resolves A and AAAA records through the system resolver.
 */
class DnsHostResolver implements HostResolver
{
    public function resolve(string $host): array
    {
        // The trailing dot makes the name absolute, so no resolv.conf search domain is appended.
        $records = @dns_get_record($host . '.', DNS_A | DNS_AAAA);
        $addresses = [];

        foreach (is_array($records) ? $records : [] as $record) {
            if (isset($record['ip'])) {
                $addresses[] = $record['ip'];
            } elseif (isset($record['ipv6'])) {
                $addresses[] = $record['ipv6'];
            }
        }

        if ($addresses === []) {
            // Names served by /etc/hosts or another NSS source, which dns_get_record() does not read.
            $addresses = @gethostbynamel($host) ?: [];
        }

        return array_values(array_unique($addresses));
    }
}
