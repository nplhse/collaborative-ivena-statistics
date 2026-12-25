<?php

declare(strict_types=1);

namespace App\Statistics\DataQuality\Dto;

use App\Statistics\DataQuality\DataQualityLevel;

/**
 * Days for which data was delivered, added up over the hospitals with data in the period (#3004).
 */
final readonly class TemporalCoverageResult
{
    public function __construct(
        /** Null when no day of the period is due yet: the dimension is not applicable. */
        public ?DataQualityLevel $level,
        public int $coveredDays,
        public int $dueDays,
    ) {
    }
}
