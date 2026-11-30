<?php

namespace App\Helpers;

/**
 * company.logo_url could not be turned into an image. $reason is a short code for logs and tests;
 * it never names the host, an address or anything the remote server sent.
 */
class LogoNotFetched extends \RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct("The logo was not fetched: {$reason}.");
    }
}
