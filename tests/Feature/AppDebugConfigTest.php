<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * config/app.php parses APP_DEBUG into a boolean that stays false unless explicitly enabled.
 */
class AppDebugConfigTest extends TestCase
{
    #[DataProvider('debugValueProvider')]
    public function testDebugParsesEnvValue(?string $env, bool $expected): void
    {
        $previous = getenv('APP_DEBUG');
        $env === null ? putenv('APP_DEBUG') : putenv("APP_DEBUG={$env}");

        try {
            $config = require base_path('config/app.php');
        } finally {
            $previous === false ? putenv('APP_DEBUG') : putenv("APP_DEBUG={$previous}");
        }

        $this->assertSame($expected, $config['debug']);
    }

    public static function debugValueProvider(): array
    {
        return [
            'unset' => [null, false],
            'empty' => ['', false],
            'false' => ['false', false],
            '(false)' => ['(false)', false],
            '0' => ['0', false],
            'true' => ['true', true],
            '(true)' => ['(true)', true],
            '1' => ['1', true],
        ];
    }
}
