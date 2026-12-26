<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Support;

use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeReferenceCalendar;
use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeReferenceTally;

/**
 * Tallies one weekday and day-time block of a series in the two steps the projection uses.
 */
final class ClosureVolumeWindowTally
{
    /**
     * @param list<array{0: \DateTimeImmutable, 1: \DateTimeImmutable}> $ranges
     * @param array<string, int>                                        $hourly      Y-m-d H:00:00 => count
     * @param array<string, true>                                       $coveredDays
     * @param array<string, true>                                       $blocked     Y-m-d H:00:00 => true
     *
     * @return array<int, ClosureVolumeReferenceTally> hour => tally
     */
    public static function byHour(array $ranges, int $weekday, int $dayTimeBucket, array $hourly, array $coveredDays, array $blocked): array
    {
        $calendar = new ClosureVolumeReferenceCalendar();

        return $calendar->tallySlots($calendar->windowSlots($ranges, $weekday, $dayTimeBucket, $coveredDays), $dayTimeBucket, $hourly, $blocked);
    }
}
