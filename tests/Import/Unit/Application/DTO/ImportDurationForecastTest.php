<?php

declare(strict_types=1);

namespace App\Tests\Import\Unit\Application\DTO;

use App\Import\Application\DTO\ImportDurationForecast;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ImportDurationForecastTest extends TestCase
{
    public function testTheEstimateIsTheMedianOfTheFiveRunsWithTheMostSimilarFileSize(): void
    {
        $runs = [
            ['fileSize' => 10, 'seconds' => 1],
            ['fileSize' => 900, 'seconds' => 100],
            ['fileSize' => 1100, 'seconds' => 500],
            ['fileSize' => 9000, 'seconds' => 4000],
            ['fileSize' => 1000, 'seconds' => 200],
            ['fileSize' => 1050, 'seconds' => 130],
            ['fileSize' => 950, 'seconds' => 120],
            ['fileSize' => 9500, 'seconds' => 5000],
        ];

        // Closest to 1000: 100, 120, 130, 200 and 500 seconds.
        self::assertSame(130, ImportDurationForecast::fromRecentRuns($runs, 1000, 0)->expectedSeconds);
    }

    public function testFourRunsAreNotEnoughForAnEstimate(): void
    {
        self::assertNull(ImportDurationForecast::fromRecentRuns($this->runs(4, 90), 1000, 0)->expectedSeconds);
    }

    /** @return iterable<string, array{int, int, int}> */
    public static function patience(): iterable
    {
        yield 'twice the estimate' => [5, 90, 180];
        yield 'at least one minute' => [5, 10, 60];
        yield 'five minutes without an estimate' => [0, 0, 300];
    }

    #[DataProvider('patience')]
    public function testAnImportIsLateFromThisTimeOn(int $runs, int $seconds, int $lateAfter): void
    {
        self::assertFalse(ImportDurationForecast::fromRecentRuns($this->runs($runs, $seconds), 1000, $lateAfter - 1)->isLate());
        self::assertTrue(ImportDurationForecast::fromRecentRuns($this->runs($runs, $seconds), 1000, $lateAfter)->isLate());
    }

    /** @return list<array{fileSize: int, seconds: int}> */
    private function runs(int $count, int $seconds): array
    {
        return array_fill(0, $count, ['fileSize' => 1000, 'seconds' => $seconds]);
    }
}
