<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\ClosureAnalytics\Application\Volume;

use App\Statistics\ClosureAnalytics\Application\ClosureEventAssignmentPhase;
use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeAnchor;
use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeBucket;
use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeClock;
use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeHourPlanner;
use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeMetricKind;
use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeRelevance;
use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeWindowAggregator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The context and the windows of closure analytics count elapsed hours, also across the daylight-saving switches in
 * Europe/Berlin (#2325). Before, `modify('-6 hours')` moved 7 hours across the night the clocks go back and 5 hours
 * across the night they go forward.
 *
 * 25 October 2026: 03:00 CEST becomes 02:00 CET. 29 March 2026: 02:00 CET becomes 03:00 CEST.
 */
final class ClosureVolumeElapsedHoursTest extends TestCase
{
    /**
     * @return iterable<string, array{string, int, string}>
     */
    public static function shifts(): iterable
    {
        // Instant, hours (negative: before), expected instant with its UTC offset.
        yield 'autumn, 6 h before 05:00 CET' => ['2026-10-25 05:00:00', -6, '2026-10-25T00:00:00+02:00'];
        yield 'autumn, 3 h before 05:00 CET' => ['2026-10-25 05:00:00', -3, '2026-10-25T02:00:00+01:00'];
        yield 'autumn, 6 h after 23:00 CEST' => ['2026-10-24 23:00:00', 6, '2026-10-25T04:00:00+01:00'];
        yield 'autumn, 1 h after 01:30 CEST' => ['2026-10-25 01:30:00', 1, '2026-10-25T02:30:00+02:00'];
        yield 'spring, 6 h before 06:00 CEST' => ['2026-03-29 06:00:00', -6, '2026-03-28T23:00:00+01:00'];
        yield 'spring, 6 h after 23:00 CET' => ['2026-03-28 23:00:00', 6, '2026-03-29T06:00:00+02:00'];
        yield 'ordinary day' => ['2026-06-02 15:25:00', -6, '2026-06-02T09:25:00+02:00'];
    }

    #[DataProvider('shifts')]
    public function testShiftsByElapsedHours(string $at, int $hours, string $expected): void
    {
        $instant = new \DateTimeImmutable($at, ClosureVolumeClock::zone());
        $shifted = $hours < 0 ? ClosureVolumeClock::hoursBefore($instant, -$hours) : ClosureVolumeClock::hoursAfter($instant, $hours);

        self::assertSame($expected, $shifted->format('c'));
        self::assertSame($hours * 3600, $shifted->getTimestamp() - $instant->getTimestamp());
    }

    public function testTheContextBeforeAClosureIsSixHoursAcrossTheRepeatedHour(): void
    {
        // 05:00–06:00 CET: the context before starts at 00:00 CEST, 6 h earlier (before #2325 at 23:00 CEST, 7 h).
        $ranges = new ClosureVolumeHourPlanner()->ranges($this->anchor('2026-10-25 05:00:00', '2026-10-25 06:00:00'), $this->now());
        $before = $ranges[0];

        self::assertFalse($before[0]);
        self::assertSame('2026-10-25 00:00:00', $before[1][0]->startKey());
        self::assertSame(6 * 3600, array_sum(array_map(static fn (ClosureVolumeBucket $bucket): int => $bucket->seconds, $before[1])));
    }

    public function testTheSixHourWindowsRequestSixHours(): void
    {
        $windows = new ClosureVolumeWindowAggregator()->aggregate(
            [],
            new \DateTimeImmutable('2026-10-25 05:00:00', ClosureVolumeClock::zone()),
            new \DateTimeImmutable('2026-10-25 06:00:00', ClosureVolumeClock::zone()),
            $this->now(),
            true,
        );
        $requested = [];
        foreach ($windows as $window) {
            $requested[$window->kind] = $window->requestedSeconds;
        }

        self::assertSame(3600, $requested['pre_1']);
        self::assertSame(3 * 3600, $requested['pre_3']);
        self::assertSame(6 * 3600, $requested['pre_6']);
        self::assertSame(6 * 3600, $requested['post_6']);
    }

    public function testTheAllocationListAroundAnEventUsesSixElapsedHours(): void
    {
        [$from] = ClosureEventAssignmentPhase::Before->bounds(
            new \DateTimeImmutable('2026-10-25 05:00:00', ClosureVolumeClock::zone()),
            new \DateTimeImmutable('2026-10-25 06:00:00', ClosureVolumeClock::zone()),
        );
        [, $to] = ClosureEventAssignmentPhase::After->bounds(
            new \DateTimeImmutable('2026-10-24 20:00:00', ClosureVolumeClock::zone()),
            new \DateTimeImmutable('2026-10-24 23:00:00', ClosureVolumeClock::zone()),
        );

        self::assertSame('2026-10-25T00:00:00+02:00', $from->format('c'));
        self::assertSame('2026-10-25T04:00:00+01:00', $to->format('c'));
    }

    private function anchor(string $startsAt, string $endsAt): ClosureVolumeAnchor
    {
        $zone = ClosureVolumeClock::zone();

        return new ClosureVolumeAnchor(1, 1, 'department', 0, 7, ClosureVolumeMetricKind::Emergency, ClosureVolumeRelevance::Closed, 1, [[
            new \DateTimeImmutable($startsAt, $zone),
            new \DateTimeImmutable($endsAt, $zone),
        ]]);
    }

    private function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('2026-11-30 12:00:00', ClosureVolumeClock::zone());
    }
}
