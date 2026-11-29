<?php

namespace App\Helpers;

/**
 * Thrown by PublicHost when a host or URL may not be contacted. The message never names the host
 * or its addresses, so callers can log it without leaking the destination.
 */
class HostNotAllowed extends \RuntimeException
{
}
