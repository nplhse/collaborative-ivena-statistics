<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\ClosureAnalytics\Application\Volume;

use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeBurdenAggregator;
use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeBurdenSlice;
use PHPUnit\Framework\TestCase;

final class ClosureVolumeBurdenAggregatorTest extends TestCase
{
    public function testOverlappingPopulationsAreCountedOnceAndDifferentDepartmentsAdd(): void
    {
        $aggregator = new ClosureVolumeBurdenAggregator();
        $cutoff = new \DateTimeImmutable('2026-06-02 10:00:00');
        $totals = $aggregator->aggregate([
            new ClosureVolumeBurdenSlice(1, 7, 'emergency', '2026-06-02 10:00:00', 2, 4, 3600, 3600, $cutoff),
            new ClosureVolumeBurdenSlice(1, 7, 'emergency', '2026-06-02 10:00:00', 9, 9, 3600, 3600, $cutoff->modify('+1 hour')),
            new ClosureVolumeBurdenSlice(1, 8, 'emergency', '2026-06-02 10:00:00', 1, 1, 3600, 3600, $cutoff),
        ]);

        self::assertEqualsWithDelta(3.0, $totals->observedArea ?? 0.0, 0.0001);
        self::assertEqualsWithDelta(5.0, $totals->expectedArea ?? 0.0, 0.0001);
        self::assertSame(2, $totals->sliceCount);
    }

    public function testStreamedSlicesKeepTheEarliestOverlappingCutoffPerHourAndWeightBoundaryHours(): void
    {
        $cutoff = new \DateTimeImmutable('2026-06-02 10:00:00');
        $slices = static function () use ($cutoff): \Generator {
            // 10:00: the later cutoff arrives first; the earlier one (observed 2, expected 4) wins.
            yield new ClosureVolumeBurdenSlice(1, 7, 'emergency', '2026-06-02 10:00:00', 9, 9, 3600, 3600, $cutoff->modify('+1 hour'));
            yield new ClosureVolumeBurdenSlice(1, 7, 'emergency', '2026-06-02 10:00:00', 2, 4, 3600, 3600, $cutoff);
            // 11:00: the earliest cutoff lies outside the period and is skipped; half of the next one counts (6 * 0.5, 8 * 0.5).
            yield new ClosureVolumeBurdenSlice(1, 7, 'emergency', '2026-06-02 11:00:00', 100, 100, 3600, 0, $cutoff->modify('-1 hour'));
            yield new ClosureVolumeBurdenSlice(1, 7, 'emergency', '2026-06-02 11:00:00', 6, 8, 3600, 1800, $cutoff);
            // 12:00: no expected area marks the reference as partial.
            yield new ClosureVolumeBurdenSlice(1, 7, 'emergency', '2026-06-02 12:00:00', 1, null, 3600, 3600, $cutoff);
        };

        $totals = new ClosureVolumeBurdenAggregator()->aggregate($slices());

        self::assertEqualsWithDelta(2.0 + 3.0 + 1.0, $totals->observedArea ?? 0.0, 0.0001);
        self::assertEqualsWithDelta(4.0 + 4.0, $totals->expectedArea ?? 0.0, 0.0001);
        self::assertTrue($totals->partialReference);
        self::assertFalse($totals->partialObservation);
        self::assertSame(3, $totals->sliceCount);
    }
}
