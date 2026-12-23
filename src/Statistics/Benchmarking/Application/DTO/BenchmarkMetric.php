<?php

declare(strict_types=1);

namespace App\Statistics\Benchmarking\Application\DTO;

final readonly class BenchmarkMetric
{
    public function __construct(
        public BenchmarkMetricKey $key,
        /** Null when the side has no value: no cases, or no case with the field (#1788). */
        public ?float $primaryValue,
        public ?float $comparisonValue,
        /** Null when either value is null. */
        public ?float $absoluteDelta,
        public ?float $relativeDelta,
        public ?float $ratio,
        public BenchmarkMetricFormat $format,
        public int $primaryNumerator = 0,
        public int $primaryDenominator = 0,
        public int $comparisonNumerator = 0,
        public int $comparisonDenominator = 0,
        /** Text shown instead of a side's value when its cell is hidden (#1858); deltas and ratio are null then. */
        public ?string $primarySuppressionLabel = null,
        public ?string $comparisonSuppressionLabel = null,
        /** Means and medians: the number of values the side's value rests on (#2869); null for counts and rates. */
        public ?int $primaryObservations = null,
        public ?int $comparisonObservations = null,
        /** Means and medians: the side has cases, but none with a value. Without cases the value is not applicable (#2996). */
        public bool $primaryMissing = false,
        public bool $comparisonMissing = false,
    ) {
    }

    /**
     * Ratio and relative delta are null when the comparison value is 0: they are undefined then, not 0
     * (#1231, #1252). The comparison values are never negative.
     */
    public function hasRatio(): bool
    {
        return null !== $this->ratio;
    }
}
