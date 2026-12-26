<?php

declare(strict_types=1);

namespace App\Allocation\Application\Hospital;

use Symfony\Component\Clock\ClockInterface;

final readonly class OpenRouteServiceCallPacer
{
    private const int RETRY_AFTER_CAP_SECONDS = 60;

    public function __construct(
        private ClockInterface $clock,
    ) {
    }

    public function pauseBetweenCalls(bool $delayBeforeNextFetch, int $delayMs): void
    {
        if (!$delayBeforeNextFetch || $delayMs <= 0) {
            return;
        }

        $this->clock->sleep($delayMs / 1000);
    }

    public function pauseForRetryAfter(?int $retryAfterSeconds, int $delayMs): void
    {
        if ($delayMs <= 0) {
            return;
        }

        $milliseconds = null !== $retryAfterSeconds
            ? $this->cappedRetryAfter($retryAfterSeconds) * 1000
            : $delayMs;

        if ($milliseconds <= 0) {
            return;
        }

        $this->clock->sleep($milliseconds / 1000);
    }

    /**
     * The pause a server asks for, at most RETRY_AFTER_CAP_SECONDS, so a large Retry-After cannot hold the worker.
     *
     * @psalm-taint-escape sleep
     */
    private function cappedRetryAfter(int $seconds): int
    {
        return min($seconds, self::RETRY_AFTER_CAP_SECONDS);
    }
}
