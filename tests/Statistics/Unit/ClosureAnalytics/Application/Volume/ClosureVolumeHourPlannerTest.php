<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\ClosureAnalytics\Application\Volume;

use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeAnchor;
use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeClock;
use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeMetricKind;
use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeNeighbourIndex;
use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeQuality;
use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeRelevance;
use App\Tests\Statistics\Support\ClosureVolumeReferenceFixtures;
use PHPUnit\Framework\TestCase;

final class ClosureVolumeHourPlannerTest extends TestCase
{
    use ClosureVolumeReferenceFixtures;

    public function testTwelveHourNightClosureIsNotHalfOfTheDay(): void
    {
        $closure = $this->closure('2026-06-02 00:00:00', '2026-06-02 06:00:00');
        $slots = [];
        foreach (range(0, 23) as $hour) {
            for ($week = 1; $week <= 4; ++$week) {
                $day = new \DateTimeImmutable('2026-06-02')->modify(sprintf('-%d weeks', $week))->format('Y-m-d');
                $slots[] = $this->slot(sprintf('%s %02d:00:00', $day, $hour), $hour < 6 ? 0 : 10);
            }
        }
        $drafts = $this->planner()->plan(
            $closure,
            new \DateTimeImmutable('2026-06-03 12:00:00', ClosureVolumeClock::zone()),
            [],
            $this->rateMap($slots),
            $this->rateMap($slots),
            ['2026-06-02' => true],
            ClosureVolumeNeighbourIndex::fromIntervals([]),
            null,
        );
        $during = array_values(array_filter(
            $drafts,
            static fn (\App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeHourDraft $draft): bool => $draft->inClosure,
        ));

        $expected = 0.0;
        foreach ($during as $draft) {
            $expected += $draft->expectedArea ?? 0.0;
        }
        self::assertEqualsWithDelta(0.0, $expected, 0.0001);
        self::assertNotEqualsWithDelta(90.0, $expected, 0.0001);
    }

    public function testPartialHourUsesItsOwnDuration(): void
    {
        $closure = $this->closure('2026-06-02 10:00:00', '2026-06-02 10:30:00');
        $slots = [];
        for ($week = 1; $week <= 4; ++$week) {
            $day = new \DateTimeImmutable('2026-06-02')->modify(sprintf('-%d weeks', $week))->format('Y-m-d');
            $slots[] = $this->slot($day.' 10:00:00', 10);
        }
        $drafts = $this->planner()->plan(
            $closure,
            new \DateTimeImmutable('2026-06-03 12:00:00', ClosureVolumeClock::zone()),
            ['d|7|emergency|2026-06-02 10:00:00|2026-06-02 10:30:00' => 3, 'h|emergency|2026-06-02 10:00:00|2026-06-02 10:30:00' => 9],
            $this->rateMap($slots),
            $this->rateMap($slots),
            ['2026-06-02' => true],
            ClosureVolumeNeighbourIndex::fromIntervals([]),
            null,
        );
        $during = array_values(array_filter(
            $drafts,
            static fn (\App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeHourDraft $draft): bool => $draft->inClosure,
        ));

        self::assertCount(1, $during);
        self::assertSame(1800, $during[0]->bucketSeconds);
        self::assertEqualsWithDelta(5.0, $during[0]->expectedArea ?? 0.0, 0.0001);
        self::assertEqualsWithDelta(3.0, $during[0]->observedArea ?? 0.0, 0.0001);
    }

    public function testLaterPartialOfTheSameClockHourKeepsItsOwnCount(): void
    {
        $zone = ClosureVolumeClock::zone();
        $firstStart = new \DateTimeImmutable('2026-06-02 10:10:00', $zone);
        $firstEnd = new \DateTimeImmutable('2026-06-02 10:20:00', $zone);
        $secondStart = new \DateTimeImmutable('2026-06-02 10:40:00', $zone);
        $secondEnd = new \DateTimeImmutable('2026-06-02 10:50:00', $zone);
        $closure = new ClosureVolumeAnchor(4, 1, 'department', 0, 7, ClosureVolumeMetricKind::Emergency, ClosureVolumeRelevance::Closed, 1, [[$firstStart, $firstEnd], [$secondStart, $secondEnd]]);
        $drafts = $this->planner()->plan(
            $closure,
            new \DateTimeImmutable('2026-06-03 12:00:00', $zone),
            [
                'd|7|emergency|2026-06-02 10:10:00|2026-06-02 10:20:00' => 2,
                'd|7|emergency|2026-06-02 10:40:00|2026-06-02 10:50:00' => 5,
            ],
            [],
            [],
            ['2026-06-02' => true],
            ClosureVolumeNeighbourIndex::fromIntervals([]),
            null,
        );
        $during = array_values(array_filter(
            $drafts,
            static fn (\App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeHourDraft $draft): bool => $draft->inClosure,
        ));

        self::assertCount(2, $during);
        self::assertEqualsWithDelta(2.0, $during[0]->observedArea ?? 0.0, 0.0001);
        self::assertEqualsWithDelta(5.0, $during[1]->observedArea ?? 0.0, 0.0001);
    }

    public function testFullHourReadsNestedHourCounts(): void
    {
        $closure = $this->closure('2026-06-02 10:00:00', '2026-06-02 11:00:00');
        $slots = [];
        for ($week = 1; $week <= 4; ++$week) {
            $day = new \DateTimeImmutable('2026-06-02')->modify(sprintf('-%d weeks', $week))->format('Y-m-d');
            $slots[] = $this->slot($day.' 10:00:00', 4);
        }
        $drafts = $this->planner()->plan(
            $closure,
            new \DateTimeImmutable('2026-06-03 12:00:00', ClosureVolumeClock::zone()),
            ['d|7|emergency' => ['2026-06-02 10:00:00' => 4], 'h|emergency' => ['2026-06-02 10:00:00' => 9]],
            $this->rateMap($slots),
            $this->rateMap($slots),
            ['2026-06-02' => true],
            ClosureVolumeNeighbourIndex::fromIntervals([]),
            null,
        );
        $during = array_values(array_filter(
            $drafts,
            static fn (\App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeHourDraft $draft): bool => $draft->inClosure,
        ));

        self::assertCount(1, $during);
        self::assertEqualsWithDelta(4.0, $during[0]->observedArea ?? 0.0, 0.0001);
        self::assertEqualsWithDelta(9.0, $during[0]->observedHospital ?? 0.0, 0.0001);
    }

    public function testUncoveredObservationIsNotZeroAndNeighbourInfluencesOnlyTheMargin(): void
    {
        $closure = $this->closure('2026-06-02 10:00:00', '2026-06-02 11:00:00');
        $neighbour = $this->neighbour('2026-06-02 09:00:00', '2026-06-02 10:00:00', 8);
        $slots = [];
        for ($week = 1; $week <= 4; ++$week) {
            $day = new \DateTimeImmutable('2026-06-02')->modify(sprintf('-%d weeks', $week))->format('Y-m-d');
            $slots[] = $this->slot($day.' 10:00:00', 2);
            $slots[] = $this->slot($day.' 09:00:00', 2);
        }
        $drafts = $this->planner()->plan(
            $closure,
            new \DateTimeImmutable('2026-06-03 12:00:00', ClosureVolumeClock::zone()),
            [],
            $this->rateMap($slots),
            $this->rateMap($slots),
            ['2026-06-01' => true],
            ClosureVolumeNeighbourIndex::fromIntervals([$neighbour]),
            null,
        );
        $base = $drafts;
        $during = array_values(array_filter($base, static fn (\App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeHourDraft $draft): bool => $draft->inClosure));
        $pre = array_values(array_filter(
            $base,
            static fn (\App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeHourDraft $draft): bool => !$draft->inClosure && $draft->bucketStart < $closure->startsAt && $draft->influenced,
        ));

        self::assertSame(ClosureVolumeQuality::Incomplete->value, $during[0]->quality);
        self::assertNull($during[0]->observedArea);
        self::assertNotEmpty($pre);
    }
}
