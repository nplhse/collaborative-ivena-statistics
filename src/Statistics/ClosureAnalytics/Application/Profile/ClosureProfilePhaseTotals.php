<?php

declare(strict_types=1);

namespace App\Statistics\ClosureAnalytics\Application\Profile;

final readonly class ClosureProfilePhaseTotals
{
    public function __construct(
        public int $contributingEvents,
        public ?float $observedMean,
        public ?float $expectedMean,
        public ?float $dedupedObserved,
        public ?float $dedupedExpected,
        public bool $hoursReused,
        public bool $lineSuppressed,
    ) {
    }

    /**
     * Mean rate deviation, every event weighted the same (#1020: it used the median under a "Ø" label).
     */
    public function rateDeviation(): ?float
    {
        if (null === $this->observedMean || null === $this->expectedMean) {
            return null;
        }

        return $this->observedMean - $this->expectedMean;
    }

    public function volumeDeviation(): ?float
    {
        if (null === $this->dedupedObserved || null === $this->dedupedExpected) {
            return null;
        }

        return $this->dedupedObserved - $this->dedupedExpected;
    }

    /**
     * The equal-weighted rate and the total volume can deviate in opposite directions: in the total, long closures
     * count more. The page explains this when it happens.
     */
    public function deviationsDisagree(): bool
    {
        $rate = $this->rateDeviation();
        $volume = $this->volumeDeviation();

        return null !== $rate && null !== $volume && $rate * $volume < 0;
    }
}
