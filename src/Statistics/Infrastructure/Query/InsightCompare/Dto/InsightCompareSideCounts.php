<?php

declare(strict_types=1);

namespace App\Statistics\Infrastructure\Query\InsightCompare\Dto;

final readonly class InsightCompareSideCounts
{
    public function __construct(
        public int $total,
        public int $withPhysician,
        public int $resus,
        public int $cathlab,
        public int $cpr,
        public int $ventilated,
        public int $shock,
        public int $pregnant,
        public int $workAccident,
        public int $infectious,
        public int $urgencyEmergency,
        public int $urgencyInpatient,
        public int $urgencyOutpatient,
        public int $nightDaytime,
        public int $weekend,
        public int $age80Plus,
        public int $male,
        public int $female,
        public int $genderOther,
        public ?float $medianAge,
        public ?float $meanTransportMinutes,
        /** Cases with an age: the values of the median age (#2869). */
        public int $ageValid = 0,
        /** Cases with a valid transport time: the values of the mean transport time (#2869). */
        public int $transportValid = 0,
    ) {
    }

    public static function empty(): self
    {
        return new self(
            0,
            0,
            0,
            0,
            0,
            0,
            0,
            0,
            0,
            0,
            0,
            0,
            0,
            0,
            0,
            0,
            0,
            0,
            0,
            null,
            null,
        );
    }
}
