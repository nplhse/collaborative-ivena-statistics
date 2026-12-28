<?php

declare(strict_types=1);

namespace App\Statistics\DataQuality\Dto;

use App\Statistics\DataQuality\DataQualityLevel;

final readonly class DataQualityReport
{
    /**
     * @param list<DataQualityDimensionResult> $dimensions
     */
    public function __construct(
        public DataQualityLevel $overallLevel,
        public string $explanationKey,
        /** @var array<string, int|float|string> */
        public array $explanationParameters,
        public string $scopeLabel,
        public string $periodLabel,
        public CoverageResult $coverage,
        public RepresentativenessResult $representativeness,
        public SubgroupSupportResult $subgroupSupport,
        public AllocationVolumeResult $allocationVolume,
        public array $dimensions,
        public DataFreshnessResult $freshness,
        /** Median, sufficient share and histogram describe single hospitals: administrators only (#1860). */
        public bool $showsHospitalVolumes = true,
        /** Total and mean per hospital: hidden from non-admins when the result fails the comparison rule (#2795). */
        public bool $showsAllocationTotals = true,
        /** False when the viewer may not see the temporal coverage; the overall level then leaves it out (#3004, ADR 058). */
        public bool $includesTemporalCoverage = true,
    ) {
    }
}
