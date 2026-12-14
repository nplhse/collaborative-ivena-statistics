<?php

declare(strict_types=1);

namespace App\Statistics\Benchmarking\Application\DTO;

final readonly class BenchmarkHeatmapData
{
    /**
     * @param list<string>            $rowLabels
     * @param list<string>            $columnLabels
     * @param list<list<float|null>>  $deltaMatrix                null where a side's cell is hidden (#1858)
     * @param list<list<float|null>>  $primaryShareMatrix         null for a hidden cell
     * @param list<list<float|null>>  $comparisonShareMatrix      null for a hidden cell
     * @param list<list<string|null>> $primarySuppressedLabels    text of each hidden cell, same shape (empty: none)
     * @param list<list<string|null>> $comparisonSuppressedLabels text of each hidden cell, same shape (empty: none)
     */
    public function __construct(
        public array $rowLabels,
        public array $columnLabels,
        public array $deltaMatrix,
        public array $primaryShareMatrix,
        public array $comparisonShareMatrix,
        public float $maxAbsDelta,
        public array $primarySuppressedLabels = [],
        public array $comparisonSuppressedLabels = [],
    ) {
    }

    public static function empty(): self
    {
        return new self([], [], [], [], [], 0.0);
    }
}
