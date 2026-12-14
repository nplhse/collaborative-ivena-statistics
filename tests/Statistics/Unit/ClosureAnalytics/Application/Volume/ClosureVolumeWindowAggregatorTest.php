<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\ClosureAnalytics\Application\Volume;

use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeClock;
use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeNeighbourIndex;
use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeQuality;
use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeWindowAggregator;
use App\Tests\Statistics\Support\ClosureVolumeReferenceFixtures;
use PHPUnit\Framework\TestCase;

final class ClosureVolumeWindowAggregatorTest extends TestCase
{
    use ClosureVolumeReferenceFixtures;

    public function testOngoingClosureHasNoFollowUp(): void
    {
        $closure = $this->closure('2026-06-02 10:00:00', '2026-06-02 12:00:00');
        $drafts = $this->planner()->plan(
            $closure,
            new \DateTimeImmutable('2026-06-02 10:30:00', ClosureVolumeClock::zone()),
            [],
            [],
            [],
            ['2026-06-02' => true],
            ClosureVolumeNeighbourIndex::fromIntervals([]),
            null,
        );
        $post = array_values(array_filter($drafts, static fn (\App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeHourDraft $draft): bool => $draft->bucketStart >= $closure->endsAt));
        self::assertSame([], $post);

        $windows = new ClosureVolumeWindowAggregator()->aggregate(
            $drafts,
            $closure->startsAt,
            $closure->endsAt,
            new \DateTimeImmutable('2026-06-02 10:30:00', ClosureVolumeClock::zone()),
            true,
        );
        $postWindow = $this->window($windows, 'post_1');
        $during = $this->window($windows, 'during');
        self::assertSame(ClosureVolumeQuality::Ongoing, $postWindow->quality);
        self::assertNull($postWindow->observedArea);
        self::assertFalse($during->complete);
        self::assertNull(new ClosureVolumeWindowAggregator()->comparison($windows));
    }

    public function testCumulativeWindowsOverlapAndInfluencedOnesStayOutOfTheComparison(): void
    {
        $closure = $this->closure('2026-06-02 12:00:00', '2026-06-02 13:00:00');
        $slots = [];
        foreach ([9, 10, 11, 12, 13] as $hour) {
            for ($week = 1; $week <= 4; ++$week) {
                $day = new \DateTimeImmutable('2026-06-02')->modify(sprintf('-%d weeks', $week))->format('Y-m-d');
                $slots[] = $this->slot(sprintf('%s %02d:00:00', $day, $hour), 2);
            }
        }
        $neighbour = $this->neighbour('2026-06-02 11:00:00', '2026-06-02 12:00:00', 8);
        $drafts = $this->planner()->plan(
            $closure,
            new \DateTimeImmutable('2026-06-03 00:00:00', ClosureVolumeClock::zone()),
            [
                'd|7|emergency|2026-06-02 10:00:00|2026-06-02 11:00:00' => 4,
                'd|7|emergency|2026-06-02 11:00:00|2026-06-02 12:00:00' => 2,
                'd|7|emergency|2026-06-02 12:00:00|2026-06-02 13:00:00' => 1,
                'h|emergency|2026-06-02 12:00:00|2026-06-02 13:00:00' => 6,
            ],
            $this->rateMap($slots),
            $this->rateMap($slots),
            ['2026-06-02' => true],
            ClosureVolumeNeighbourIndex::fromIntervals([$neighbour]),
            null,
        );
        $base = $drafts;
        $aggregator = new ClosureVolumeWindowAggregator();
        $windows = $aggregator->aggregate($base, $closure->startsAt, $closure->endsAt, new \DateTimeImmutable('2026-06-03 00:00:00', ClosureVolumeClock::zone()), true);
        $pre1 = $this->window($windows, 'pre_1');
        $pre3 = $this->window($windows, 'pre_3');

        self::assertGreaterThan($pre1->observedArea ?? 0.0, $pre3->observedArea ?? 0.0);
        self::assertTrue($pre1->influenced);
        self::assertSame(ClosureVolumeQuality::Influenced, $pre1->quality);
        self::assertNull($aggregator->comparison($windows));
        self::assertSame(6.0, $this->window($windows, 'during')->observedHospital);
    }
}
