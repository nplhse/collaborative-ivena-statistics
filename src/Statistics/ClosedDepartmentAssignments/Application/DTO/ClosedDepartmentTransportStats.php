<?php

declare(strict_types=1);

namespace App\Statistics\ClosedDepartmentAssignments\Application\DTO;

final readonly class ClosedDepartmentTransportStats
{
    /**
     * @param list<ClosedDepartmentDistributionRow> $closedBuckets
     * @param list<ClosedDepartmentDistributionRow> $regularBuckets
     * @param list<ClosedDepartmentDistributionRow> $totalBuckets
     */
    public function __construct(
        public ?float $closedMeanMinutes,
        public ?float $regularMeanMinutes,
        public ?float $meanDeltaMinutes,
        public array $closedBuckets,
        public array $regularBuckets,
        public array $totalBuckets,
        /** Texts of means whose values fail the cell rule, and the number of values of shown means (#2869). */
        public ?string $closedMeanSuppressionLabel = null,
        public ?string $regularMeanSuppressionLabel = null,
        public ?int $closedMeanObservations = null,
        public ?int $regularMeanObservations = null,
    ) {
    }

    public static function empty(): self
    {
        return new self(null, null, null, [], [], []);
    }
}
