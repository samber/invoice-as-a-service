<?php

use App\Logging\RedactSensitiveDataTap;
use Monolog\Handler\StreamHandler;
use Monolog\Handler\SyslogUdpHandler;
use Monolog\Processor\PsrLogMessageProcessor;

// Every channel below must list this tap: it masks secrets (URL queries, tokens, passwords...) in the
// records it writes. tests/Feature/LogRedactionTest fails when a channel misses it.
$redactSecrets = [RedactSensitiveDataTap::class];

return [

    /*
    |--------------------------------------------------------------------------
    | Default Log Channel
    |--------------------------------------------------------------------------
    |
    | This option defines the default log channel that gets used when writing
    | messages to the logs. The name specified in this option should match
    | one of the channels defined in the "channels" configuration array.
    |
    */

    // An empty APP_LOG (as left in a copied .env) falls back too: an empty channel name breaks every log call.
    'default' => env('APP_LOG') ?: 'errorlog',

    /*
    |--------------------------------------------------------------------------
    | Deprecations Log Channel
    |--------------------------------------------------------------------------
    |
    | This option controls the log channel that should be used to log warnings
    | regarding deprecated PHP and library features. This allows you to get
    | your application ready for upcoming major versions of dependencies.
    |
    */

    'deprecations' => [
        'channel' => env('LOG_DEPRECATIONS_CHANNEL', 'null'),
        'trace' => env('LOG_DEPRECATIONS_TRACE', false),
    ],

    /*
    |--------------------------------------------------------------------------
    | Log Channels
    |--------------------------------------------------------------------------
    |
    | Here you may configure the log channels for your application. Out of
    | the box, Laravel uses the Monolog PHP logging library. This gives
    | you a variety of powerful log handlers / formatters to utilize.
    |
    | Available Drivers: "single", "daily", "slack", "syslog",
    |                    "errorlog", "custom", "stack"
    |
    */

    'channels' => [
        'stack' => [
            'driver' => 'stack',
            'tap' => $redactSecrets,
            'channels' => ['single'],
            'ignore_exceptions' => false,
        ],

        'single' => [
            'driver' => 'single',
            'tap' => $redactSecrets,
            'path' => storage_path('logs/laravel.log'),
            'level' => getenv('LOG_LEVEL') ? getenv('LOG_LEVEL') : 'debug',
            'replace_placeholders' => true,
        ],

        'daily' => [
            'driver' => 'daily',
            'tap' => $redactSecrets,
            'path' => storage_path('logs/laravel.log'),
            'level' => getenv('LOG_LEVEL') ? getenv('LOG_LEVEL') : 'debug',
            'replace_placeholders' => true,
            'days' => 7,
        ],

        'monthly' => [
            'driver' => 'monthly',
            'tap' => $redactSecrets,
            'path' => storage_path('logs/laravel.log'),
            'level' => getenv('LOG_LEVEL') ? getenv('LOG_LEVEL') : 'debug',
            'max_files' => 3,
            'replace_placeholders' => true,
        ],

        'slack' => [
            'driver' => 'slack',
            'tap' => $redactSecrets,
            'url' => env('LOG_SLACK_WEBHOOK_URL'),
            'username' => 'Laravel Log',
            'emoji' => ':boom:',
            'level' => getenv('LOG_LEVEL') ? getenv('LOG_LEVEL') : 'debug',
            'replace_placeholders' => true,
        ],

        // Laravel's own papertrail and stderr channels are repeated here: a channel defined by the
        // framework only would miss the redaction tap.
        'papertrail' => [
            'driver' => 'monolog',
            'tap' => $redactSecrets,
            'level' => getenv('LOG_LEVEL') ? getenv('LOG_LEVEL') : 'debug',
            'handler' => env('LOG_PAPERTRAIL_HANDLER', SyslogUdpHandler::class),
            'handler_with' => [
                'host' => env('PAPERTRAIL_URL'),
                'port' => env('PAPERTRAIL_PORT'),
                'connectionString' => 'tls://' . env('PAPERTRAIL_URL') . ':' . env('PAPERTRAIL_PORT'),
            ],
            'processors' => [PsrLogMessageProcessor::class],
        ],

        'stderr' => [
            'driver' => 'monolog',
            'tap' => $redactSecrets,
            'level' => getenv('LOG_LEVEL') ? getenv('LOG_LEVEL') : 'debug',
            'handler' => StreamHandler::class,
            'handler_with' => [
                'stream' => 'php://stderr',
            ],
            'formatter' => env('LOG_STDERR_FORMATTER'),
            'processors' => [PsrLogMessageProcessor::class],
        ],

        'syslog' => [
            'driver' => 'syslog',
            'tap' => $redactSecrets,
            'level' => getenv('LOG_LEVEL') ? getenv('LOG_LEVEL') : 'debug',
            'replace_placeholders' => true,
        ],

        'null' => [
            'driver' => 'monolog',
            'tap' => $redactSecrets,
            'handler' => Monolog\Handler\NullHandler::class,
        ],

        'errorlog' => [
            'driver' => 'errorlog',
            'tap' => $redactSecrets,
            'level' => getenv('LOG_LEVEL') ? getenv('LOG_LEVEL') : 'debug',
            'replace_placeholders' => true,
        ],
    ],

];
