<?php

namespace App\Logging;

use Illuminate\Log\Logger;

/**
 * Attaches RedactSensitiveData to a log channel. List it under the `tap` key of every channel in
 * config/logging.php: Laravel applies it when the channel is created, and a stack applies it to
 * its own records. A stack inherits the processors of its member channels, hence the duplicate check.
 */
class RedactSensitiveDataTap
{
    public function __invoke(Logger $logger): void
    {
        $monolog = $logger->getLogger();

        foreach ($monolog->getProcessors() as $processor) {
            if ($processor instanceof RedactSensitiveData) {
                return;
            }
        }

        $monolog->pushProcessor(new RedactSensitiveData());
    }
}
