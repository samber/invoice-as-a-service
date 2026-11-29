<?php

namespace App\Helpers;

/**
 * Looks up the addresses of a host name. PublicHost depends on this interface so that tests can
 * answer from a fixed table instead of real DNS.
 */
interface HostResolver
{
    /**
     * @param  string  $host  lower-case host name, without trailing dot
     * @return string[] IPv4 and IPv6 addresses; empty when the name does not resolve
     */
    public function resolve(string $host): array;
}
