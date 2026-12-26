<?php

declare(strict_types=1);

namespace App\Statistics\CaseFlow\Infrastructure\Query\Dto;

final readonly class CaseFlowOriginRow
{
    /**
     * @param list<int> $hospitalIds          hospitals that received the cases
     * @param list<int> $emergencyHospitalIds hospitals that received the emergencies
     */
    public function __construct(
        public int $dispatchAreaId,
        public string $originName,
        public int $caseCount,
        public int $emergencyCount,
        public array $hospitalIds = [],
        public array $emergencyHospitalIds = [],
    ) {
    }
}
