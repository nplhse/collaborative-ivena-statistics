<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\ClosureAnalytics\Application\Timeline;

use App\Statistics\Application\DTO\StatisticsPeriodBounds;
use App\Statistics\ClosureAnalytics\Application\DTO\ClosureEventType;
use App\Statistics\ClosureAnalytics\Application\DTO\ClosureTimelineSegment;
use App\Statistics\ClosureAnalytics\Application\Timeline\ClosureTimelineBar;
use App\Statistics\ClosureAnalytics\Application\Timeline\ClosureTimelineLane;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ClosureTimelineLane::class)]
final class ClosureTimelineLaneTest extends TestCase
{
    /**
     * The view has 10 hours, from 10:00 to 20:00, so one hour is 10 %.
     */
    public function testBarsAreCutAtTheViewAndMergedPerEvent(): void
    {
        $lanes = ClosureTimelineLane::fromSegments([
            $this->segment('Cardiology', 'emergency', 'a', '08:00', '12:00'),
            $this->segment('Cardiology', 'emergency', 'b', '13:00', '14:00'),
            $this->segment('Cardiology', 'emergency', 'b', '14:00', '15:00'),
            $this->segment('Cardiology', 'emergency', 'c', '15:00', '16:00'),
            $this->segment('Cardiology', 'inpatient', 'a', '19:00', '23:00'),
        ], new StatisticsPeriodBounds(new \DateTimeImmutable('2026-01-05 10:00'), new \DateTimeImmutable('2026-01-05 20:00')));

        self::assertSame(
            [
                'Cardiology emergency' => ['a 0 20', 'b 30 20', 'c 50 10'],
                'Cardiology inpatient' => ['a 90 10'],
            ],
            array_combine(
                array_map(static fn (ClosureTimelineLane $lane): string => $lane->departmentName.' '.$lane->careLevel, $lanes),
                array_map(static fn (ClosureTimelineLane $lane): array => array_map(
                    static fn (ClosureTimelineBar $bar): string => \sprintf('%s %d %d', $bar->segment->eventKey, $bar->left, $bar->width),
                    $lane->bars,
                ), $lanes),
            ),
        );
        self::assertSame('08:00', $lanes[0]->bars[0]->segment->startsAt->format('H:i'), 'The label keeps the real start.');
        self::assertSame('15:00', $lanes[0]->bars[1]->endsAt->format('H:i'));
    }

    private function segment(string $department, string $careLevel, string $event, string $from, string $to): ClosureTimelineSegment
    {
        return new ClosureTimelineSegment(1, 'Hospital', $department, $careLevel, $event, ClosureEventType::Single, 1, new \DateTimeImmutable('2026-01-05 '.$from), new \DateTimeImmutable('2026-01-05 '.$to));
    }
}
