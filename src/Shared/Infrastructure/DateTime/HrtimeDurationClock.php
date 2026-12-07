<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\DateTime;

use App\Shared\Application\DateTime\DurationClockInterface;
use App\Shared\Application\DateTime\NanosecondDurationClock;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * The one place in application code that reads `hrtime()` (#1755). It is monotonic: unlike `microtime()`, it does
 * not jump when the system clock is set (NTP, daylight saving time), so a duration is never negative or skewed.
 *
 * The test environment replaces it with `App\Tests\Support\DateTime\ClockDurationClock` (`when@test` in config/services.yaml).
 *
 * @psalm-suppress UnusedClass Wired via #[AsAlias] for DurationClockInterface.
 */
#[AsAlias(DurationClockInterface::class)]
final readonly class HrtimeDurationClock extends NanosecondDurationClock
{
    #[\Override]
    protected function nanoseconds(): int
    {
        return hrtime(true);
    }
}
