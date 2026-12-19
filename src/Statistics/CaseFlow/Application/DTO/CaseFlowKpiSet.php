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
    ) {
    }
}
