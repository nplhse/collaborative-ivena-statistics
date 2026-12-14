<?php

declare(strict_types=1);

namespace App\Tests\Shared\Unit\Infrastructure\DateTime;

use App\Shared\Infrastructure\DateTime\HrtimeDurationClock;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Production durations come from the monotonic hrtime() (#1755). Real time cannot be predicted, so this only checks
 * that the marks are hrtime() values and never run backwards; the conversion is in `NanosecondDurationClockTest`.
 */
#[CoversClass(HrtimeDurationClock::class)]
final class HrtimeDurationClockTest extends TestCase
{
    public function testTheStartMarkIsTheMonotonicClock(): void
    {
        $before = hrtime(true);

        $started = new HrtimeDurationClock()->start();

        self::assertGreaterThanOrEqual($before, $started);
        self::assertLessThanOrEqual(hrtime(true), $started);
    }

    public function testElapsedTimeIsNeverNegative(): void
    {
        $durations = new HrtimeDurationClock();
        $started = $durations->start();

        $elapsed = $durations->elapsedNanoseconds($started);

        self::assertGreaterThanOrEqual(0, $elapsed);
    }
}
