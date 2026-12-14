<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\Application;

use App\Statistics\Application\ComparisonWideningLadder;
use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\Application\DTO\StatisticsFilterPeriod;
use App\Statistics\Application\DTO\StatisticsFilterScope;
use PHPUnit\Framework\TestCase;

final class ComparisonWideningLadderTest extends TestCase
{
    public function testDispatchAreaAndMonthWidenStepByStepPeriodFirst(): void
    {
        $filter = new StatisticsFilter(
            StatisticsFilterScope::DispatchArea,
            null,
            null,
            StatisticsFilterPeriod::Month,
            2026,
            5,
            dispatchAreaId: 7,
        );

        self::assertSame([
            // one step
            'dispatch_area:7 quarter 2026 Q2',
            'state:3 month 2026 M5',
            // two steps
            'dispatch_area:7 year 2026',
            'state:3 quarter 2026 Q2',
            'public month 2026 M5',
            // three steps
            'dispatch_area:7 all',
            'state:3 year 2026',
            'public quarter 2026 Q2',
            // four steps
            'state:3 all',
            'public year 2026',
            // five steps
            'public all',
        ], $this->describe(ComparisonWideningLadder::candidates($filter, 3)));
    }

    public function testStateAndLastTwelveMonthsOnlyWidenToAllHospitalsAndAllTime(): void
    {
        $filter = new StatisticsFilter(StatisticsFilterScope::State, null, null, StatisticsFilterPeriod::Last12Months, stateId: 3);

        self::assertSame(
            ['state:3 all', 'public last_12_months', 'public all'],
            $this->describe(ComparisonWideningLadder::candidates($filter)),
        );
    }

    public function testDispatchAreaWithoutKnownStateSkipsTheStateStep(): void
    {
        $filter = new StatisticsFilter(StatisticsFilterScope::DispatchArea, null, null, StatisticsFilterPeriod::AllTime, dispatchAreaId: 7);

        self::assertSame(['public all'], $this->describe(ComparisonWideningLadder::candidates($filter)));
    }

    public function testFixedPeriodOnlyWidensTheScope(): void
    {
        $filter = new StatisticsFilter(StatisticsFilterScope::Hospital, 12, null, StatisticsFilterPeriod::Month, 2026, 3);

        self::assertSame(
            ['state:4 month 2026 M3', 'public month 2026 M3'],
            $this->describe(ComparisonWideningLadder::candidates($filter, 4, widenPeriod: false)),
        );
    }

    public function testPublicAllTimeHasNothingToWiden(): void
    {
        $filter = new StatisticsFilter(StatisticsFilterScope::Public, null, null, StatisticsFilterPeriod::AllTime);

        self::assertSame([], ComparisonWideningLadder::candidates($filter));
    }

    /**
     * @param list<StatisticsFilter> $filters
     *
     * @return list<string>
     */
    private function describe(array $filters): array
    {
        return array_map(static function (StatisticsFilter $filter): string {
            $scope = match ($filter->scope) {
                StatisticsFilterScope::State => 'state:'.$filter->stateId,
                StatisticsFilterScope::DispatchArea => 'dispatch_area:'.$filter->dispatchAreaId,
                StatisticsFilterScope::Hospital => 'hospital:'.$filter->hospitalId,
                default => $filter->scope->value,
            };
            $period = match ($filter->period) {
                StatisticsFilterPeriod::Month => sprintf('month %d M%d', $filter->referenceYear, $filter->referenceMonth),
                StatisticsFilterPeriod::Quarter => sprintf('quarter %d Q%d', $filter->referenceYear, $filter->referenceQuarter),
                StatisticsFilterPeriod::Year => sprintf('year %d', $filter->referenceYear),
                default => $filter->period->value,
            };

            return $scope.' '.$period;
        }, $filters);
    }
}
