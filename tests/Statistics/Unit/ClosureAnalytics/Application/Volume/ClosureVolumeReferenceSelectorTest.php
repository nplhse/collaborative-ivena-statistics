<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\ClosureAnalytics\Application\Volume;

use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeReferenceMode;
use App\Tests\Statistics\Support\ClosureVolumeReferenceFixtures;
use PHPUnit\Framework\TestCase;

final class ClosureVolumeReferenceSelectorTest extends TestCase
{
    use ClosureVolumeReferenceFixtures;

    public function testSelectsSameWeekdayAndHourAndIgnoresOtherHours(): void
    {
        $slots = [
            $this->slot('2026-05-05 10:00:00', 4),
            $this->slot('2026-05-12 10:00:00', 6),
            $this->slot('2026-05-19 10:00:00', 2),
            $this->slot('2026-05-26 10:00:00', 8),
            $this->slot('2026-05-05 11:00:00', 100),
            $this->slot('2026-05-06 10:00:00', 100),
        ];

        $rate = $this->selector(4)->select(2, 10, 2, $slots);

        self::assertSame(ClosureVolumeReferenceMode::WeekdayHour, $rate->mode);
        self::assertEqualsWithDelta(5.0, $rate->hourlyRate ?? 0.0, 0.0001);
        self::assertSame(4, $rate->slotCount);
    }

    public function testFallsBackToDayTimeBucketWhenTheExactHourIsSparse(): void
    {
        $slots = [
            $this->slot('2026-05-05 10:00:00', 2),
            $this->slot('2026-05-12 10:00:00', 2),
            $this->slot('2026-05-19 10:00:00', 2),
            $this->slot('2026-05-05 09:00:00', 8),
            $this->slot('2026-05-12 09:00:00', 8),
        ];

        $rate = $this->selector(4)->select(2, 10, 2, $slots);

        self::assertSame(ClosureVolumeReferenceMode::DayTimeBucket, $rate->mode);
        self::assertSame(5, $rate->slotCount);
        self::assertEqualsWithDelta(4.4, $rate->hourlyRate ?? 0.0, 0.0001);
    }

    public function testInsufficientReferenceDoesNotBecomeZero(): void
    {
        $rate = $this->selector(4)->select(2, 10, 2, [
            $this->slot('2026-05-05 10:00:00', 3),
            $this->slot('2026-05-12 09:00:00', 3),
        ]);

        self::assertSame(ClosureVolumeReferenceMode::Insufficient, $rate->mode);
        self::assertNull($rate->hourlyRate);
        self::assertNull($rate->expectedForSeconds(3600));
    }
}
