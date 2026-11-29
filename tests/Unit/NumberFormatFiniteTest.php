<?php

namespace Tests\Unit;

use App\Helpers\NumberFormat;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * INF and NaN cannot be printed. Validation rejects them before a render, these tests cover the
 * second line of defence: formatting never throws.
 */
class NumberFormatFiniteTest extends TestCase
{
    public static function nonFiniteNumbers(): array
    {
        return [
            'INF' => [INF],
            '-INF' => [-INF],
            'NAN' => [NAN],
            'numeric string overflow' => ['1e309'],
        ];
    }

    #[DataProvider('nonFiniteNumbers')]
    public function testFormatAutoDoesNotThrowOnNonFiniteNumbers(float|string $number): void
    {
        $this->assertSame('0.00', NumberFormat::formatAuto($number, 2, '1,234.56'));
        $this->assertSame('0', NumberFormat::formatAuto($number, 0, '1,234.56'));
    }

    #[DataProvider('nonFiniteNumbers')]
    public function testFormatDoesNotThrowOnNonFiniteNumbers(float|string $number): void
    {
        $this->assertSame('0.00', NumberFormat::format($number, 2, '1,234.56'));
        $this->assertSame('0', NumberFormat::format($number, 0, '1,234.56'));
    }

    public function testFiniteNumbersAreUnchanged(): void
    {
        $this->assertSame('1,000,000,000.00', NumberFormat::formatAuto(1e9, 2, '1,234.56'));
        $this->assertSame('-0.125', NumberFormat::formatAuto(-0.125, 2, '1,234.56'));
        $this->assertSame('0.00', NumberFormat::formatAuto(0, 2, '1,234.56'));
    }
}
