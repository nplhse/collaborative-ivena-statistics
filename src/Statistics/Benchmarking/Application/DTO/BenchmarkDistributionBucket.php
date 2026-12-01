<?php

declare(strict_types=1);

namespace App\Statistics\Benchmarking\Application\DTO;

final readonly class BenchmarkDistributionBucket
{
    public function __construct(
        public string $key,
        public string $label,
        public int $primaryCount,
        public int $comparisonCount,
        /** Null when the side has no cases (#1788). */
        public ?float $primaryShare,
        public ?float $comparisonShare,
        /** Null when the comparison share is 0: the ratio is undefined then (#1252). */
        public ?float $ratio,
        /** Text shown instead of a side's share when its cell is hidden (#1858); the ratio is null then. */
        public ?string $primarySuppressionLabel = null,
        public ?string $comparisonSuppressionLabel = null,
    ) {
    }
}
