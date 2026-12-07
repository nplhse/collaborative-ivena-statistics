<?php

declare(strict_types=1);

namespace App\Shared\Application\DateTime;

/**
 * Measures durations (ADR 021, "Durations"; #1755): how long a run, a step or a query took. Calendar time comes from
 * `ClockInterface`; durations come from here, never from `microtime()` or `hrtime()`.
 *
 * `start()` returns a start mark; pass it back to read the time elapsed since then. The service keeps no state, so
 * measurements may overlap and nest. In production the marks come from the monotonic `hrtime()`; in the test
 * environment they follow the clock, so `mockTime()` and `sleep()` decide every duration.
 */
interface DurationClockInterface
{
    /**
     * A start mark in nanoseconds. Only meaningful for the elapsed*() methods of the same service.
     */
    public function start(): int;

    public function elapsedNanoseconds(int $start): int;

    /** Rounded to whole milliseconds. */
    public function elapsedMilliseconds(int $start): int;

    public function elapsedSeconds(int $start): float;
}
