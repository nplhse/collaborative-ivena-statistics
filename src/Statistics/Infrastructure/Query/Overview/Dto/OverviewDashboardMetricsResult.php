<?php

declare(strict_types=1);

namespace App\Statistics\Infrastructure\Query\Overview\Dto;

final readonly class OverviewDashboardMetricsResult
{
    /**
     * @param array<string, int>       $genderCounts
     * @param array<int, int>          $urgencyCounts
     * @param array<string, int>       $ageGroupCounts
     * @param array<string, list<int>> $hospitalsByCell hospitals behind each count (#1858), keys as in GetOverviewDashboardMetricsQuery
     */
    public function __construct(
        public int $scopedTotal,
        public int $withPhysician,
        public int $cpr,
        public int $ventilated,
        public int $shock,
        public int $pregnant,
        public int $workAccident,
        public int $infectious,
        public int $cathlab,
        public int $resus,
        public array $genderCounts,
        public array $urgencyCounts,
        public int $nightDaytime,
        public int $weekend,
        public ?float $medianAge,
        public ?float $meanTransportMinutes,
        public array $ageGroupCounts,
        public array $hospitalsByCell = [],
        /** Cases with an age: the values of the median age (#2869). */
        public int $ageValid = 0,
        /** Cases with a valid transport time: the values of the mean transport time (#2869). */
        public int $transportValid = 0,
    ) {
    }

    public static function empty(): self
    {
        return new self(0, 0, 0, 0, 0, 0, 0, 0, 0, 0, [], [], 0, 0, null, null, []);
    }

    public function toSummaryResult(): OverviewSummaryResult
    {
        return new OverviewSummaryResult(
            $this->scopedTotal,
            $this->withPhysician,
            $this->cpr,
            $this->ventilated,
            $this->shock,
            $this->pregnant,
            $this->workAccident,
            $this->infectious,
            $this->cathlab,
            $this->resus,
        );
    }

    /**
     * @return array{with_physician:int,cpr:int,ventilated:int,shock:int,pregnant:int,work_accident:int,infectious:int}
     */
    public function clinicalCounts(): array
    {
        return $this->toSummaryResult()->clinicalCounts();
    }

    /**
     * @return array{cathlab:int,resus:int}
     */
    public function resourceCounts(): array
    {
        return $this->toSummaryResult()->resourceCounts();
    }
}
