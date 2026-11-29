<?php

declare(strict_types=1);

namespace App\Tests\Shared\Doubles;

use Psr\Clock\ClockInterface;

/**
 * A clock that moves forward by a fixed step every time it is read, so a runtime limit can be reached without
 * waiting. Starts at a fixed date; an optional callback runs on every read (for example to send a signal mid-run).
 */
final class SteppingClock implements ClockInterface
{
    private \DateTimeImmutable $now;

    private int $reads = 0;

    /**
     * @param (\Closure(int): void)|null $onRead receives the number of the read, starting at 1
     */
    public function __construct(
        private readonly float $stepSeconds,
        string $start = '2026-11-27 10:00:00',
        private readonly ?\Closure $onRead = null,
    ) {
        $this->now = new \DateTimeImmutable($start);
    }

    #[\Override]
    public function now(): \DateTimeImmutable
    {
        ++$this->reads;
        if ($this->onRead instanceof \Closure) {
            ($this->onRead)($this->reads);
        }

        $current = $this->now;
        $this->now = $current->modify(sprintf('+%d microseconds', (int) round($this->stepSeconds * 1_000_000)));

        return $current;
    }
}
