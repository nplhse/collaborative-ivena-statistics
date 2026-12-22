<?php

declare(strict_types=1);

namespace App\Statistics\CaseFlow\Application\DTO;

final readonly class CaseFlowKpiSet
{
    public function __construct(
        public int $totalCases,
        public ?float $regionalSharePercent,
        public ?float $meanTransportMinutes,
        public ?float $inflowSharePercent = null,
        public ?float $outflowSharePercent = null,
        /** The mean transport time's text when its values fail the cell rule, and its number of values (#2869). */
        public ?string $meanTransportSuppressionLabel = null,
        public ?int $meanTransportObservations = null,
    ) {
    }
}
