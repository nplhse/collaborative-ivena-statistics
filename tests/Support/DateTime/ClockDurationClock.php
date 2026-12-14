<?php

declare(strict_types=1);

namespace App\Tests\Support\DateTime;

use App\Shared\Application\DateTime\NanosecondDurationClock;
use Psr\Clock\ClockInterface;

/**
 * The duration clock of the test environment (#1755): durations follow the clock, so a test with `mockTime()` gets 0
 * unless it lets time pass with `sleep()`, and can then expect exact values. Without `mockTime()` it measures real
 * time. Unit tests pass a `MockClock` directly: `new ClockDurationClock($clock)`.
 */
final readonly class ClockDurationClock extends NanosecondDurationClock
{
    public function __construct(
        private ClockInterface $clock,
    ) {
    }

    #[\Override]
    protected function nanoseconds(): int
    {
        $now = $this->clock->now();

        return (int) $now->format('U') * 1_000_000_000 + (int) $now->format('u') * 1_000;
    }
}
