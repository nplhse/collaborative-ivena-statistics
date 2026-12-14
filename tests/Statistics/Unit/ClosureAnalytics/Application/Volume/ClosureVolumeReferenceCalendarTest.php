<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\ClosureAnalytics\Application\Volume;

use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeClock;
use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeInterval;
use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeReferenceCalendar;
use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeReferenceMode;
use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeReferenceSlot;
use App\Tests\Statistics\Support\ClosureVolumeReferenceFixtures;
use PHPUnit\Framework\TestCase;

final class ClosureVolumeReferenceCalendarTest extends TestCase
{
    use ClosureVolumeReferenceFixtures;

    public function testBuildOmitsUncoveredDaysFromTheReferenceWindow(): void
    {
        $zone = ClosureVolumeClock::zone();
        $cutoff = new \DateTimeImmutable('2026-06-02 10:00:00', $zone);

        self::assertSame([], new ClosureVolumeReferenceCalendar()->build(
            $cutoff,
            8,
            ['2026-05-05 10:00:00' => 4],
            [],
            [],
        ));

        $covered = ['2026-05-05' => true];
        $tallies = new ClosureVolumeReferenceCalendar()->tallyWindow(
            [[$cutoff->modify('-8 weeks'), $cutoff]],
            2,
            2,
            ['sk1' => ['2026-05-05 10:00:00' => 2, '2026-05-05 11:00:00' => 3]],
            $covered,
            [],
        );
        self::assertSame([6, 7, 8, 9, 10, 11], array_keys($tallies['sk1']));
        self::assertSame(1, $tallies['sk1'][10]->primaryCount);
        self::assertSame(2, $tallies['sk1'][10]->primarySum);
        self::assertSame(6, $tallies['sk1'][10]->fallbackCount);
        self::assertSame(5, $tallies['sk1'][10]->fallbackSum);
    }

    public function testKnownClosureHoursAreLeftOutOfTheReferenceAndUncoveredDaysAreNotZeros(): void
    {
        $zone = ClosureVolumeClock::zone();
        $cutoff = new \DateTimeImmutable('2026-06-02 11:00:00', $zone);
        $covered = [];
        $counts = [];
        foreach (['2026-05-05', '2026-05-12', '2026-05-19', '2026-05-26'] as $day) {
            $covered[$day] = true;
            $counts[$day.' 10:00:00'] = 4;
            $counts[$day.' 09:00:00'] = 4;
        }
        $blocking = ClosureVolumeInterval::fromParts(
            9,
            1,
            4,
            'emergency',
            new \DateTimeImmutable('2026-05-12 10:00:00'),
            new \DateTimeImmutable('2026-05-12 11:00:00'),
        );

        $slots = new ClosureVolumeReferenceCalendar()->build($cutoff, 8, $counts, $covered, [$blocking]);
        $hours = array_map(static fn (ClosureVolumeReferenceSlot $slot): string => $slot->hourStart->format('Y-m-d H:i'), $slots);

        self::assertNotContains('2026-05-12 10:00', $hours);
        self::assertNotContains('2026-04-28 10:00', $hours);
        self::assertContains('2026-05-05 10:00', $hours);
        $ten = array_values(array_filter(
            $slots,
            static fn (ClosureVolumeReferenceSlot $slot): bool => 10 === $slot->hour,
        ));
        self::assertCount(3, $ten);
        $selected = $this->selector(4)->select(2, 10, 2, $slots);
        self::assertSame(ClosureVolumeReferenceMode::DayTimeBucket, $selected->mode);
        $calendar = new ClosureVolumeReferenceCalendar();
        $tallied = $this->selector(4)->fromTally($calendar->tallyWindow(
            [[$cutoff->modify('-8 weeks'), $cutoff]],
            2,
            2,
            ['sk1' => $counts],
            $covered,
            ['sk1' => $calendar->blockedHours([$blocking])],
        )['sk1'][10]);
        self::assertSame($selected->mode, $tallied->mode);
        self::assertSame($selected->slotCount, $tallied->slotCount);
        self::assertSame(1, $tallied->blockedSlotCount, 'The blocked 10:00 slot of 12 May.');
        self::assertEqualsWithDelta($selected->hourlyRate ?? 0.0, $tallied->hourlyRate ?? 0.0, 0.0001);
    }
}
