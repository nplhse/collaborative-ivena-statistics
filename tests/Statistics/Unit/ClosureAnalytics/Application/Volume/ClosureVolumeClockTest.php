<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\ClosureAnalytics\Application\Volume;

use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeClock;
use PHPUnit\Framework\TestCase;

final class ClosureVolumeClockTest extends TestCase
{
    public function testSpringForwardMeasuresActualSeconds(): void
    {
        $buckets = ClosureVolumeClock::split(
            new \DateTimeImmutable('2026-03-29 01:30:00', ClosureVolumeClock::zone()),
            new \DateTimeImmutable('2026-03-29 03:30:00', ClosureVolumeClock::zone()),
        );

        $seconds = 0;
        foreach ($buckets as $bucket) {
            $seconds += $bucket->seconds;
        }
        self::assertSame(3600, $seconds);
        self::assertNotContains(2, array_map(static fn (\App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeBucket $bucket): int => $bucket->hour, $buckets));
    }

    public function testFallBackKeepsTheRepeatedHourInOneBucket(): void
    {
        $buckets = ClosureVolumeClock::split(
            new \DateTimeImmutable('2026-10-25 01:30:00', ClosureVolumeClock::zone()),
            new \DateTimeImmutable('2026-10-25 03:30:00', ClosureVolumeClock::zone()),
        );

        self::assertSame(
            ['2026-10-25 01:30:00' => 1800, '2026-10-25 02:00:00' => 7200, '2026-10-25 03:00:00' => 1800],
            array_combine(
                array_map(static fn (\App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeBucket $bucket): string => $bucket->start->format('Y-m-d H:i:s'), $buckets),
                array_map(static fn (\App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeBucket $bucket): int => $bucket->seconds, $buckets),
            ),
        );
        self::assertSame('2026-10-25 03:00:00', $buckets[1]->end->format('Y-m-d H:i:s'));
    }

    public function testBucketGeneratorYieldsTheSameBucketsAsSplit(): void
    {
        $start = new \DateTimeImmutable('2026-10-24 22:15:00', ClosureVolumeClock::zone());
        $end = new \DateTimeImmutable('2026-10-25 04:45:00', ClosureVolumeClock::zone());

        self::assertEquals(ClosureVolumeClock::split($start, $end), iterator_to_array(ClosureVolumeClock::buckets($start, $end), false));
        self::assertSame([], iterator_to_array(ClosureVolumeClock::buckets($end, $start), false));
    }
}
