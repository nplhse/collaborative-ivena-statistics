<?php

declare(strict_types=1);

namespace App\Statistics\Application\Widget;

/**
 * Without observations every value is null. A single observation has a median, but no quartiles and percentiles
 * (ADR 059, "Minimum counts").
 */
final readonly class ReleasedStatistic implements ReleasedResultInterface
{
    /**
     * @param array<int, float> $percentiles percentile => value
     * @param int               $hospitals   hospitals with observations
     */
    public function __construct(
        public ?float $median,
        public ?float $q1,
        public ?float $q3,
        public array $percentiles,
        public int $observations,
        public int $hospitals,
    ) {
    }
}
