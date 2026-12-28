<?php

declare(strict_types=1);

namespace App\Statistics\ClosureAnalytics\Application\Volume;

/**
 * Several hospitals are summed as numerators; shares are not averaged.
 */
final readonly class ClosureVolumeBurdenTotals
{
    public function __construct(
        public ?float $observedArea,
        public ?float $expectedArea,
        public ?float $absoluteDeviation,
        public ?float $relativeDeviation,
        public bool $partialReference,
        public bool $partialObservation,
        public int $sliceCount,
    ) {
    }

    public static function fromSums(
        ?float $observedArea,
        ?float $expectedArea,
        bool $partialReference,
        bool $partialObservation,
        int $sliceCount,
    ): self {
        return new self(
            $observedArea,
            $expectedArea,
            ClosureVolumeDeviation::absolute($observedArea, $expectedArea),
            ClosureVolumeDeviation::relative($observedArea, $expectedArea),
            $partialReference,
            $partialObservation,
            $sliceCount,
        );
    }
}
