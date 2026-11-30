<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Crypt;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Environment variables read by config/app.php (ENV, APP_KEY), config/logging.php (LOG_LEVEL),
 * config/queue.php (QUEUE_CONNECTION) and config/filesystems.php (FILESYSTEM_DISK, APP_ENDPOINT):
 * unset value, set value, empty value, .env-style values and the ignored legacy names.
 */
class ConfigEnvReads2Test extends TestCase
{
    /** A well-formed Laravel key: "base64:" followed by 32 random bytes. */
    private const KEY = 'base64:dGVzdC1rZXktMzItYnl0ZXMtZm9yLXRoZS10ZXN0cyE=';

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

    // ENV

    #[DataProvider('environmentProvider')]
    public function testAppEnvReadsEnv(?string $env, string $expected): void
    {
        $config = $this->loadConfig('app', ['ENV' => $env]);

        $this->assertSame($expected, $config['env']);
    }

    public static function environmentProvider(): array
    {
        return [
            'unset is production' => [null, 'production'],
            'dev' => ['dev', 'dev'],
            'prod' => ['prod', 'prod'],
            // The empty string counts as unset, as it did with getenv().
            'empty string is production' => ['', 'production'],
        ];
    }

    public function testAppEnvHonorsEnvFileValues(): void
    {
        // A .env file fills $_SERVER and $_ENV but not the process environment, which getenv() reads.
        $config = $this->loadConfig('app', ['ENV' => 'dev'], false);

        $this->assertSame('dev', $config['env']);
    }

    // APP_KEY

    #[DataProvider('keyProvider')]
    public function testAppKeyReadsAppKey(?string $env, string $expected): void
    {
        $config = $this->loadConfig('app', ['APP_KEY' => $env]);

        $this->assertSame($expected, $config['key']);
    }

    public static function keyProvider(): array
    {
        return [
            'unset is an empty key' => [null, ''],
            'empty string is an empty key' => ['', ''],
            'base64 key is kept with its prefix' => [self::KEY, self::KEY],
            'plain 32 characters key' => ['0123456789abcdef0123456789abcdef', '0123456789abcdef0123456789abcdef'],
        ];
    }

    public function testAppKeyHonorsEnvFileValues(): void
    {
        $config = $this->loadConfig('app', ['APP_KEY' => self::KEY], false);

        $this->assertSame(self::KEY, $config['key']);
    }

    public function testConfiguredKeyEncryptsAndDecrypts(): void
    {
        $config = $this->loadConfig('app', ['APP_KEY' => self::KEY]);

        $this->app['config']->set('app.key', $config['key']);
        $this->app->forgetInstance('encrypter');
        Crypt::clearResolvedInstance('encrypter');

        $this->assertSame('invoice', Crypt::decryptString(Crypt::encryptString('invoice')));
    }

    // LOG_LEVEL

    /** Levels of every channel that sets one. */
    private function channelLevels(?string $level, bool $processEnv = true): array
    {
        $config = $this->loadConfig('logging', ['LOG_LEVEL' => $level], $processEnv);

        $levels = [];
        foreach ($config['channels'] as $name => $channel) {
            if (array_key_exists('level', $channel)) {
                $levels[$name] = $channel['level'];
            }
        }

        return $levels;
    }

    public function testLogLevelDefaultsToDebugOnEveryChannel(): void
    {
        $levels = $this->channelLevels(null);

        $this->assertCount(8, $levels);
        $this->assertSame(['debug'], array_values(array_unique($levels)));
    }

    public function testLogLevelAppliesToEveryChannel(): void
    {
        $levels = $this->channelLevels('warning');

        $this->assertCount(8, $levels);
        $this->assertSame(['warning'], array_values(array_unique($levels)));
    }

    public function testEmptyLogLevelFallsBackToDebug(): void
    {
        $this->assertSame(['debug'], array_values(array_unique($this->channelLevels(''))));
    }

    public function testLogLevelHonorsEnvFileValues(): void
    {
        $this->assertSame(['error'], array_values(array_unique($this->channelLevels('error', false))));
    }

    // QUEUE_CONNECTION

    #[DataProvider('queueProvider')]
    public function testQueueDefaultReadsQueueConnection(array $env, string $expected): void
    {
        $config = $this->loadConfig('queue', $env + ['QUEUE_CONNECTION' => null, 'QUEUE_DRIVER' => null]);

        $this->assertSame($expected, $config['default']);
    }

    public static function queueProvider(): array
    {
        return [
            'unset is sync' => [[], 'sync'],
            'set' => [['QUEUE_CONNECTION' => 'database'], 'database'],
            'legacy name is ignored' => [['QUEUE_DRIVER' => 'redis'], 'sync'],
            'new name wins over the legacy one' => [['QUEUE_CONNECTION' => 'database', 'QUEUE_DRIVER' => 'redis'], 'database'],
        ];
    }

    // FILESYSTEM_DISK

    #[DataProvider('diskProvider')]
    public function testFilesystemDefaultReadsFilesystemDisk(array $env, string $expected): void
    {
        $config = $this->loadConfig('filesystems', $env + ['FILESYSTEM_DISK' => null, 'FILESYSTEM_DRIVER' => null]);

        $this->assertSame($expected, $config['default']);
    }

    public static function diskProvider(): array
    {
        return [
            'unset is local' => [[], 'local'],
            'set' => [['FILESYSTEM_DISK' => 's3'], 's3'],
            'legacy name is ignored' => [['FILESYSTEM_DRIVER' => 's3'], 'local'],
        ];
    }

    // Public disk URL

    #[DataProvider('publicUrlProvider')]
    public function testPublicDiskUrlFollowsAppEndpoint(array $env, string $expected): void
    {
        $config = $this->loadConfig('filesystems', $env + ['APP_ENDPOINT' => null, 'APP_URL' => null]);

        $this->assertSame($expected, $config['disks']['public']['url']);
    }

    public static function publicUrlProvider(): array
    {
        return [
            'unset falls back to localhost' => [[], 'http://localhost/storage'],
            'set' => [['APP_ENDPOINT' => 'https://invoices.example.com'], 'https://invoices.example.com/storage'],
            'APP_URL alone is ignored' => [['APP_URL' => 'https://other.example.com'], 'http://localhost/storage'],
            'APP_URL does not override APP_ENDPOINT' => [
                ['APP_ENDPOINT' => 'https://invoices.example.com', 'APP_URL' => 'https://other.example.com'],
                'https://invoices.example.com/storage',
            ],
        ];
    }
}
