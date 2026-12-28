<?php

declare(strict_types=1);

namespace App\Statistics\ClosureAnalytics\Application\DTO;

use App\Shared\Application\DataCoverage\CoverageState;

final readonly class ClosureImportCoverageMonth
{
    /**
     * @param int $coveredDays days that the imports cover completely
     * @param int $days        calendar days of the month
     */
    public function __construct(
        public \DateTimeImmutable $month,
        public CoverageState $state,
        public int $coveredDays,
        public int $days,
    ) {
    }
}
