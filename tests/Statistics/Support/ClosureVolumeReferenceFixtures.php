<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Support;

use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeAnchor;
use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeClock;
use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeHourPlanner;
use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeInterval;
use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeMetricKind;
use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeRate;
use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeReferenceConfig;
use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeReferenceSelector;
use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeReferenceSlot;
use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeRelevance;
use PHPUnit\Framework\TestCase;

/**
 * Builders shared by the unit tests of the closure volume reference (selector, planner, window aggregator).
 *
 * @phpstan-require-extends TestCase
 */
trait ClosureVolumeReferenceFixtures
{
    protected function selector(int $minimum): ClosureVolumeReferenceSelector
    {
        return new ClosureVolumeReferenceSelector(new ClosureVolumeReferenceConfig(8, 0, $minimum));
    }

    protected function planner(): ClosureVolumeHourPlanner
    {
        return new ClosureVolumeHourPlanner();
    }

    /**
     * @param list<ClosureVolumeReferenceSlot> $slots
     *
     * @return array<string, ClosureVolumeRate>
     */
    protected function rateMap(array $slots): array
    {
        $selector = $this->selector(4);
        $rates = [];
        foreach ($slots as $slot) {
            $key = $slot->weekday.'|'.$slot->hour;
            if (isset($rates[$key])) {
                continue;
            }
            $rates[$key] = $selector->select($slot->weekday, $slot->hour, $slot->dayTimeBucket, $slots);
        }

        return $rates;
    }

    protected function slot(string $at, int $count): ClosureVolumeReferenceSlot
    {
        $start = new \DateTimeImmutable($at, ClosureVolumeClock::zone());

        return new ClosureVolumeReferenceSlot(
            $start,
            (int) $start->format('N'),
            (int) $start->format('G'),
            ClosureVolumeClock::dayTimeBucket((int) $start->format('G')),
            $count,
        );
    }

    protected function closure(string $start, string $end): ClosureVolumeAnchor
    {
        $zone = ClosureVolumeClock::zone();

        return new ClosureVolumeAnchor(
            4,
            1,
            'department',
            0,
            7,
            ClosureVolumeMetricKind::Emergency,
            ClosureVolumeRelevance::Closed,
            1,
            [[new \DateTimeImmutable($start, $zone), new \DateTimeImmutable($end, $zone)]],
        );
    }

    protected function neighbour(string $start, string $end, int $id): ClosureVolumeInterval
    {
        return ClosureVolumeInterval::fromParts(
            $id,
            1,
            7,
            'emergency',
            new \DateTimeImmutable($start),
            new \DateTimeImmutable($end),
        );
    }

    /**
     * @param list<\App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeWindowResult> $windows
     */
    protected function window(array $windows, string $kind): \App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeWindowResult
    {
        foreach ($windows as $window) {
            if ($window->kind === $kind) {
                return $window;
            }
        }

        self::fail('Missing window '.$kind);
    }
}
