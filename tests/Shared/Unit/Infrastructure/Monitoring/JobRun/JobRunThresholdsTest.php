<?php

declare(strict_types=1);

namespace App\Tests\Shared\Unit\Infrastructure\Monitoring\JobRun;

use App\Shared\Infrastructure\Monitoring\JobRun\JobRunThresholds;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class JobRunThresholdsTest extends TestCase
{
    /**
     * Limits: slow after 60 s, long run after 600 s, memory above 100 bytes.
     *
     * @param list<string> $expected
     */
    #[DataProvider('runs')]
    public function testLongRunReplacesSlowAndMemoryIsCheckedOnItsOwn(float $seconds, int $memoryBytes, array $expected): void
    {
        $thresholds = new JobRunThresholds(60, 600, 100);

        $exceeded = $thresholds->exceeded($seconds, $memoryBytes);

        self::assertSame($expected, $exceeded);
    }

    /**
     * @return iterable<string, array{float, int, list<string>}>
     */
    public static function runs(): iterable
    {
        yield 'exactly at the limits' => [60.0, 100, []];
        yield 'slow' => [61.0, 100, ['slow']];
        yield 'long run and memory' => [601.0, 101, ['long_run', 'memory']];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('partialLimits')]
    public function testMissingLimitsAreNotChecked(JobRunThresholds $thresholds, int $memoryBytes, array $expected): void
    {
        $exceeded = $thresholds->exceeded(1.0e9, $memoryBytes);

        self::assertSame($expected, $exceeded);
    }

    /**
     * @return iterable<string, array{JobRunThresholds, int, list<string>}>
     */
    public static function partialLimits(): iterable
    {
        yield 'no limits' => [new JobRunThresholds(), \PHP_INT_MAX, []];
        yield 'memory limit only' => [new JobRunThresholds(memoryBytes: 10), 11, ['memory']];
    }
}
