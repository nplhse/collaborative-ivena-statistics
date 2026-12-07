<?php

declare(strict_types=1);

namespace App\Tests\Shared\Unit\Application\DateTime;

use App\Shared\Application\DateTime\NanosecondDurationClock;
use App\Tests\Support\DateTime\ClockDurationClock;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

/**
 * The unit conversion every duration clock shares (#1755), driven by the test environment's clock-based implementation
 * and a MockClock. That production reads hrtime() is in `HrtimeDurationClockTest`.
 */
#[CoversClass(NanosecondDurationClock::class)]
#[CoversClass(ClockDurationClock::class)]
final class NanosecondDurationClockTest extends TestCase
{
    /** @return iterable<string, array{float, int, int, float}> */
    public static function durations(): iterable
    {
        // seconds passed, nanoseconds, milliseconds (rounded), seconds
        yield 'no time passed' => [0.0, 0, 0, 0.0];
        yield 'two seconds' => [2.0, 2_000_000_000, 2000, 2.0];
        yield 'half a millisecond rounds up' => [0.0015, 1_500_000, 2, 0.0015];
        yield 'below half a millisecond rounds down' => [0.000_4, 400_000, 0, 0.0004];
        yield 'over a day' => [90_000.25, 90_000_250_000_000, 90_000_250, 90_000.25];
    }

    #[DataProvider('durations')]
    public function testConvertsTheElapsedTime(float $passed, int $nanoseconds, int $milliseconds, float $seconds): void
    {
        $clock = new MockClock('2026-12-07 10:00:00.000000', 'UTC');
        $durations = new ClockDurationClock($clock);
        $started = $durations->start();

        $clock->sleep($passed);

        self::assertSame(
            [$nanoseconds, $milliseconds, $seconds],
            [$durations->elapsedNanoseconds($started), $durations->elapsedMilliseconds($started), $durations->elapsedSeconds($started)],
        );
    }

    public function testMeasurementsMayOverlap(): void
    {
        $clock = new MockClock('2026-12-07 10:00:00.000000', 'UTC');
        $durations = new ClockDurationClock($clock);
        $run = $durations->start();
        $clock->sleep(1);
        $step = $durations->start();

        $clock->sleep(2);

        self::assertSame([3000, 2000], [$durations->elapsedMilliseconds($run), $durations->elapsedMilliseconds($step)]);
    }
}
