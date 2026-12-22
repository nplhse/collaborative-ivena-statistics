<?php

declare(strict_types=1);

namespace App\Statistics\CaseFlow\Infrastructure\Query\Dto;

final readonly class CaseFlowRegionalMetricsRow
{
    public function __construct(
        public int $totalCases,
        public int $regionalCases,
        public int $fullTierCases,
        public int $emergencyCases,
        public ?float $meanTransportMinutes,
        public ?float $medianTransportMinutes,
        public int $inflowCases = 0,
        public int $outflowCases = 0,
        /** Cases with a valid transport time: the values of the mean and the median (#2869). */
        public int $transportValidCases = 0,
    ) {
    }
}
