<?php

declare(strict_types=1);

namespace App\Statistics\Benchmarking\Infrastructure\Query\Dto;

final readonly class BenchmarkAggregationResult
{
    /**
     * Cell keys of the hospital maps (#1858): the count aliases of {@see BenchmarkSideCounts} ("total", "cpr", ...)
     * and "<dimension>.<bucket key>" for distribution rows ("<dimension>.<weekday>.<bucket code>" for heatmaps).
     *
     * @param list<BenchmarkDistributionRow> $distributionRows
     * @param array<string, list<int>>       $primaryHospitalsByCell
     * @param array<string, list<int>>       $comparisonHospitalsByCell
     */
    public function __construct(
        public BenchmarkSideCounts $primary,
        public BenchmarkSideCounts $comparison,
        public array $distributionRows,
        public array $primaryHospitalsByCell = [],
        public array $comparisonHospitalsByCell = [],
    ) {
    }

    public static function empty(): self
    {
        return new self(BenchmarkSideCounts::empty(), BenchmarkSideCounts::empty(), []);
    }

    public function hasEmptyPrimaryScope(): bool
    {
        return 0 === $this->primary->total && 0 === $this->comparison->total;
    }
}
