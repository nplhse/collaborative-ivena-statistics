<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\ClosureAnalytics\Application\Volume;

use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeAnchor;
use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeBucket;
use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeClock;
use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeHourPlanner;
use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeMetricKind;
use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeRelevance;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Hour pieces of a closure around the daylight-saving switches in Europe/Berlin (#2301).
 *
 * Autumn: on Sunday 25 October 2026 the clocks go back from 03:00 CEST to 02:00 CET, so the wall-clock hour 02:00
 * passes twice. The projection keeps it as one bucket of up to 7200 seconds, keyed by its wall-clock start. Before
 * #2301 a window edge or a closure boundary exactly at 02:00 CET started a second bucket with the same start, and the
 * rebuild failed on the unique grain index.
 *
 * Spring: on Sunday 29 March 2026 the clocks go forward from 02:00 CET to 03:00 CEST; the hour 02:00 does not exist.
 *
 * Stored closure times are naive wall-clock values; an ambiguous one (02:00–02:59 on 25 October) is read as CET
 * ({@see ClosureVolumeClock::wall()}). Context: 6 hours before and after; window edges 1 and 3 hours away.
 */
final class ClosureVolumeDaylightSavingTest extends TestCase
{
    public function testAWindowEdgeAtTheSecondPassJoinsTheFirstPass(): void
    {
        // 05:00–06:00 CET: the −3 h window starts at 02:00 CET, the start of the second pass.
        $buckets = $this->buckets('2026-10-25 05:00:00', '2026-10-25 06:00:00');

        $repeated = $this->bucketsStartingAt($buckets, '2026-10-25 02:00:00');
        self::assertCount(1, $repeated);
        self::assertFalse($repeated[0][0]);
        self::assertSame(7200, $repeated[0][1]->seconds);
        self::assertSame('2026-10-25 03:00:00', $repeated[0][1]->endKey());
        $this->assertUniqueStarts($buckets);
    }

    public function testAClosureEndingAtTheAmbiguousHourKeepsTheRepeatedHourInTheClosure(): void
    {
        // 20:00 CEST until "02:00", read as 02:00 CET: 7 hours of closure (20:00–02:00 CEST is 6 h, plus the first pass).
        $buckets = $this->buckets('2026-10-24 20:00:00', '2026-10-25 02:00:00');

        $repeated = $this->bucketsStartingAt($buckets, '2026-10-25 02:00:00');
        self::assertCount(1, $repeated);
        self::assertTrue($repeated[0][0]);
        self::assertSame(7200, $repeated[0][1]->seconds);
        // The closure keeps its 7 hours plus the second pass, which joins its bucket; the context after it starts at 03:00.
        self::assertSame(8 * 3600, $this->seconds($buckets, true));
        $after = array_values(array_filter($buckets, static fn (array $piece): bool => !$piece[0] && $piece[1]->startKey() > '2026-10-25 02:00:00'));
        self::assertSame('2026-10-25 03:00:00', $after[0][1]->startKey());
        $this->assertUniqueStarts($buckets);
    }

    public function testAClosureAcrossTheRepeatedHourMeasuresFourHours(): void
    {
        // 01:00 CEST to 04:00 CET are four hours; the hour 02:00 is one bucket of 7200 seconds.
        $buckets = array_values(array_filter($this->buckets('2026-10-25 01:00:00', '2026-10-25 04:00:00'), static fn (array $piece): bool => $piece[0]));

        self::assertSame(
            ['2026-10-25 01:00:00' => 3600, '2026-10-25 02:00:00' => 7200, '2026-10-25 03:00:00' => 3600],
            $this->secondsByStart($buckets),
        );
    }

    public function testAClosureAcrossTheMissingHourMeasuresTwoHours(): void
    {
        // 01:00 CET to 04:00 CEST are two hours; there is no bucket at 02:00.
        $buckets = array_values(array_filter($this->buckets('2026-03-29 01:00:00', '2026-03-29 04:00:00'), static fn (array $piece): bool => $piece[0]));

        self::assertSame(
            ['2026-03-29 01:00:00' => 3600, '2026-03-29 03:00:00' => 3600],
            $this->secondsByStart($buckets),
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function switchNights(): iterable
    {
        yield 'clocks go back' => ['2026-10-24 18:00:00'];
        yield 'clocks go forward' => ['2026-03-28 18:00:00'];
    }

    /**
     * Every closure that starts on a quarter hour between 18:00 and 10:00 the next morning and lasts 15 minutes to
     * 8 hours: no two pieces share a wall-clock start, and no second is lost or counted twice.
     */
    #[DataProvider('switchNights')]
    public function testNoClosureAroundASwitchGivesTwoPiecesWithTheSameStart(string $from): void
    {
        $zone = ClosureVolumeClock::zone();
        $first = new \DateTimeImmutable($from, $zone);
        for ($start = $first; $start <= $first->modify('+16 hours'); $start = $start->modify('+15 minutes')) {
            for ($minutes = 15; $minutes <= 480; $minutes += 15) {
                $startsAt = $start->format('Y-m-d H:i:s');
                $endsAt = $start->modify(sprintf('+%d minutes', $minutes))->format('Y-m-d H:i:s');
                $buckets = $this->buckets($startsAt, $endsAt);
                $this->assertUniqueStarts($buckets, $startsAt.' – '.$endsAt);
                self::assertSame($this->expectedSeconds($startsAt, $endsAt), $this->seconds($buckets, null), $startsAt.' – '.$endsAt);
            }
        }
    }

    /**
     * Pieces of one closure as [in closure, bucket], computed one month later.
     *
     * @return list<array{bool, ClosureVolumeBucket}>
     */
    private function buckets(string $startsAt, string $endsAt): array
    {
        $start = ClosureVolumeClock::wall(new \DateTimeImmutable($startsAt));
        $end = ClosureVolumeClock::wall(new \DateTimeImmutable($endsAt));
        $anchor = new ClosureVolumeAnchor(1, 1, 'department', 0, 7, ClosureVolumeMetricKind::Emergency, ClosureVolumeRelevance::Closed, 1, [[$start, $end]]);

        $pieces = [];
        foreach (new ClosureVolumeHourPlanner()->ranges($anchor, new \DateTimeImmutable('2026-11-30 12:00:00', ClosureVolumeClock::zone())) as [$inClosure, $buckets]) {
            foreach ($buckets as $bucket) {
                $pieces[] = [$inClosure, $bucket];
            }
        }

        return $pieces;
    }

    /**
     * The seconds from the start of the context before to the end of the context after; joining the repeated hour
     * neither adds nor drops any. Like the planner, the context bounds are read as wall-clock times, so a context
     * that ends in the ambiguous hour ends at its CET pass.
     */
    private function expectedSeconds(string $startsAt, string $endsAt): int
    {
        $start = ClosureVolumeClock::wall(new \DateTimeImmutable($startsAt));
        $end = ClosureVolumeClock::wall(new \DateTimeImmutable($endsAt));
        if ($end <= $start) {
            return 0;
        }

        return ClosureVolumeClock::wall($end->modify('+6 hours'))->getTimestamp()
            - ClosureVolumeClock::wall($start->modify('-6 hours'))->getTimestamp();
    }

    /**
     * @param list<array{bool, ClosureVolumeBucket}> $buckets
     */
    private function seconds(array $buckets, ?bool $inClosure): int
    {
        $seconds = 0;
        foreach ($buckets as [$in, $bucket]) {
            if (null === $inClosure || $in === $inClosure) {
                $seconds += $bucket->seconds;
            }
        }

        return $seconds;
    }

    /**
     * @param list<array{bool, ClosureVolumeBucket}> $buckets
     *
     * @return array<string, int>
     */
    private function secondsByStart(array $buckets): array
    {
        $seconds = [];
        foreach ($buckets as [, $bucket]) {
            $seconds[$bucket->startKey()] = $bucket->seconds;
        }

        return $seconds;
    }

    /**
     * @param list<array{bool, ClosureVolumeBucket}> $buckets
     *
     * @return list<array{bool, ClosureVolumeBucket}>
     */
    private function bucketsStartingAt(array $buckets, string $start): array
    {
        return array_values(array_filter($buckets, static fn (array $piece): bool => $piece[1]->startKey() === $start));
    }

    /**
     * @param list<array{bool, ClosureVolumeBucket}> $buckets
     */
    private function assertUniqueStarts(array $buckets, string $message = ''): void
    {
        $starts = array_map(static fn (array $piece): string => $piece[1]->startKey(), $buckets);
        self::assertSame(array_values(array_unique($starts)), $starts, $message);
    }
}
