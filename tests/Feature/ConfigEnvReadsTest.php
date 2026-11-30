<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Environment variables read by config/app.php (APP_ENDPOINT), config/logging.php (APP_LOG) and
 * config/cache.php (CACHE_STORE): unset value, set value and the ignored legacy CACHE_DRIVER.
 */
class ConfigEnvReadsTest extends TestCase
{
    /** Requests per window of the `throttle` middleware wired in bootstrap/app.php. */
    private const RATE_LIMIT = 120;

    /**
     * Re-reads a config file with the given variables set (null unsets), then restores the
     * previous values. Laravel's env() reads $_SERVER and $_ENV, getenv() reads the process
     * environment: by default every source is set, $processEnv = false leaves the process
     * environment out the way a .env file does.
     */
    private function loadConfig(string $file, array $env, bool $processEnv = true): array
    {
        $previous = [];
        foreach ($env as $name => $value) {
            $previous[$name] = [
                'server' => array_key_exists($name, $_SERVER) ? $_SERVER[$name] : null,
                'env' => array_key_exists($name, $_ENV) ? $_ENV[$name] : null,
                'process' => getenv($name),
            ];
            $this->setVariable($name, $value, $processEnv);
        }

        try {
            return require base_path("config/{$file}.php");
        } finally {
            foreach ($previous as $name => $before) {
                $this->restoreVariable($name, $before);
            }
        }
    }

    private function setVariable(string $name, ?string $value, bool $processEnv): void
    {
        if ($value === null) {
            unset($_SERVER[$name], $_ENV[$name]);
            putenv($name);

            return;
        }

        $_SERVER[$name] = $value;
        $_ENV[$name] = $value;
        $processEnv ? putenv("{$name}={$value}") : putenv($name);
    }

    private function restoreVariable(string $name, array $before): void
    {
        $before['server'] === null ? $this->forget($_SERVER, $name) : $_SERVER[$name] = $before['server'];
        $before['env'] === null ? $this->forget($_ENV, $name) : $_ENV[$name] = $before['env'];
        $before['process'] === false ? putenv($name) : putenv("{$name}={$before['process']}");
    }

    private function forget(array &$bag, string $name): void
    {
        unset($bag[$name]);
    }

    // APP_ENDPOINT

    #[DataProvider('endpointProvider')]
    public function testAppUrlReadsAppEndpoint(?string $env, string $expected): void
    {
        $config = $this->loadConfig('app', ['APP_ENDPOINT' => $env]);

        $this->assertSame($expected, $config['url']);
    }

    public static function endpointProvider(): array
    {
        return [
            'unset falls back to localhost' => [null, 'http://localhost'],
            'set' => ['https://invoices.example.com', 'https://invoices.example.com'],
            'set with path' => ['https://example.com/ias', 'https://example.com/ias'],
            // env() returns an empty string as is: the default applies to an unset variable only.
            'empty string is kept' => ['', ''],
        ];
    }

    // APP_LOG

    #[DataProvider('logChannelProvider')]
    public function testDefaultLogChannelReadsAppLog(?string $env, string $expected): void
    {
        $config = $this->loadConfig('logging', ['APP_LOG' => $env]);

        $this->assertSame($expected, $config['default']);
    }

    public static function logChannelProvider(): array
    {
        return [
            'unset falls back to errorlog' => [null, 'errorlog'],
            // An empty channel name would make every log call fail, so it counts as unset.
            'empty string falls back to errorlog' => ['', 'errorlog'],
            'set' => ['stderr', 'stderr'],
            'set to a redacted channel' => ['single', 'single'],
        ];
    }

    /** A value loaded from .env lives in $_SERVER and $_ENV only: getenv() does not see it. */
    public function testDefaultLogChannelReadsAppLogFromDotenvStyleSource(): void
    {
        $config = $this->loadConfig('logging', ['APP_LOG' => 'stderr'], processEnv: false);

        $this->assertSame('stderr', $config['default']);
    }

    // CACHE_STORE

    #[DataProvider('cacheStoreProvider')]
    public function testDefaultCacheStoreReadsCacheStore(?string $store, ?string $legacyDriver, string $expected): void
    {
        $config = $this->loadConfig('cache', ['CACHE_STORE' => $store, 'CACHE_DRIVER' => $legacyDriver]);

        $this->assertSame($expected, $config['default']);
    }

    public static function cacheStoreProvider(): array
    {
        return [
            'unset falls back to file' => [null, null, 'file'],
            'array' => ['array', null, 'array'],
            'database' => ['database', null, 'database'],
            // CACHE_DRIVER was renamed to CACHE_STORE without a fallback.
            'legacy CACHE_DRIVER alone is ignored' => [null, 'array', 'file'],
            'CACHE_STORE wins over legacy CACHE_DRIVER' => ['file', 'array', 'file'],
        ];
    }

    public function testDefaultCacheStoreIsArrayInTestEnvironment(): void
    {
        $this->assertSame('array', config('cache.default'));
        $this->assertSame('array', $_SERVER['CACHE_STORE'] ?? $_ENV['CACHE_STORE'] ?? getenv('CACHE_STORE'));
        $this->assertSame('array', Cache::getDefaultDriver());
    }

    /**
     * The rate limiter counts in the default cache store: state must not leak from one test to
     * the next. Run twice, each run expects a full quota on its first request.
     */
    #[DataProvider('twoRunsProvider')]
    public function testRateLimiterStartsFreshInEachTest(string $run): void
    {
        Route::middleware('api')->get('/api/config-env-probe', fn () => 'ok');

        $remaining = [];
        foreach (range(1, 3) as $_) {
            $remaining[] = (int) $this->get('/api/config-env-probe')
                ->assertOk()
                ->headers->get('X-RateLimit-Remaining');
        }

        $this->assertSame(
            [self::RATE_LIMIT - 1, self::RATE_LIMIT - 2, self::RATE_LIMIT - 3],
            $remaining,
            "{$run}: counter carried over from another test",
        );
    }

    public static function twoRunsProvider(): array
    {
        return ['first run' => ['first'], 'second run' => ['second']];
    }
}
