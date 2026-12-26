<?php

declare(strict_types=1);

namespace App\Statistics\UI\Http\Controller;

use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\Application\DTO\StatisticsFilterPeriod;

/**
 * Query keys of one period selection, and the keys a link removes because they do not fit the new period.
 */
final readonly class PeriodQueryKeys
{
    /**
     * @param list<string> $removeForOpenPeriod
     * @param list<string> $removeForYear
     * @param list<string> $removeForQuarter
     */
    public function __construct(
        private string $period,
        private string $year,
        private string $month,
        private string $quarter,
        private array $removeForOpenPeriod,
        private array $removeForYear,
        private array $removeForQuarter,
    ) {
    }

    /**
     * @return array<string, scalar>
     */
    public function replaceParams(StatisticsFilter $filter): array
    {
        $params = [$this->period => $filter->period->value];

        if (null !== $filter->referenceYear) {
            $params[$this->year] = $filter->referenceYear;
        }
        if (null !== $filter->referenceMonth) {
            $params[$this->month] = $filter->referenceMonth;
        }
        if (null !== $filter->referenceQuarter) {
            $params[$this->quarter] = $filter->referenceQuarter;
        }

        return $params;
    }

    /**
     * @return list<string>
     */
    public function removeKeys(StatisticsFilterPeriod $period): array
    {
        return match ($period) {
            StatisticsFilterPeriod::AllTime, StatisticsFilterPeriod::Last12Months => $this->removeForOpenPeriod,
            StatisticsFilterPeriod::Year => $this->removeForYear,
            StatisticsFilterPeriod::Quarter => $this->removeForQuarter,
            StatisticsFilterPeriod::Month => [$this->quarter],
        };
    }
}
