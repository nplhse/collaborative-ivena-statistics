<?php

declare(strict_types=1);

namespace App\Shared\Application\DateTime;

/**
 * The unit conversion of every duration clock (#1755): an implementation only says where its nanoseconds come from.
 */
abstract readonly class NanosecondDurationClock implements DurationClockInterface
{
    #[\Override]
    final public function start(): int
    {
        return $this->nanoseconds();
    }

    #[\Override]
    final public function elapsedNanoseconds(int $start): int
    {
        return $this->nanoseconds() - $start;
    }

    #[\Override]
    final public function elapsedMilliseconds(int $start): int
    {
        return (int) round($this->elapsedNanoseconds($start) / 1_000_000);
    }

    #[\Override]
    final public function elapsedSeconds(int $start): float
    {
        return $this->elapsedNanoseconds($start) / 1_000_000_000;
    }

    /** The current point of the clock in nanoseconds; only differences between two points mean anything. */
    abstract protected function nanoseconds(): int;
}
