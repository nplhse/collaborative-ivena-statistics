<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\CaseFlow\Application\DTO;

use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\Application\DTO\StatisticsFilterPeriod;
use App\Statistics\Application\DTO\StatisticsFilterScope;
use App\Statistics\Application\DTO\StatisticsPeriodBounds;
use App\Statistics\Application\DTO\StatisticsScopeCriteria;
use App\Statistics\CaseFlow\Application\DTO\CaseFlowCriteria;
use App\Statistics\CaseFlow\Application\DTO\CaseFlowMode;
use PHPUnit\Framework\TestCase;

final class CaseFlowCriteriaTest extends TestCase
{
    public function testDetectsSingleHospitalAndDispatchAreaScopes(): void
    {
        $hospital = $this->criteria(
            new StatisticsFilter(StatisticsFilterScope::Hospital, 12, null, StatisticsFilterPeriod::Last12Months),
        );
        $dispatchArea = $this->criteria(
            new StatisticsFilter(
                StatisticsFilterScope::DispatchArea,
                null,
                null,
                StatisticsFilterPeriod::Last12Months,
                dispatchAreaId: 15,
            ),
        );
        $public = $this->criteria(
            new StatisticsFilter(StatisticsFilterScope::Public, null, null, StatisticsFilterPeriod::Last12Months),
        );

        self::assertTrue($hospital->isSingleHospital());
        self::assertFalse($hospital->isDispatchAreaScope());
        self::assertTrue($dispatchArea->isDispatchAreaScope());
        self::assertFalse($dispatchArea->isSingleHospital());
        self::assertFalse($public->isSingleHospital());
        self::assertFalse($public->isDispatchAreaScope());
        self::assertNull($hospital->originStateId());
    }

    public function testOriginStateIdIsSetOnlyForStateScope(): void
    {
        $state = $this->criteria(
            new StatisticsFilter(
                StatisticsFilterScope::State,
                null,
                null,
                StatisticsFilterPeriod::Last12Months,
                stateId: 7,
            ),
        );

        self::assertSame(7, $state->originStateId());
    }

    private function criteria(StatisticsFilter $filter): CaseFlowCriteria
    {
        return new CaseFlowCriteria(
            $filter,
            StatisticsScopeCriteria::public(),
            new StatisticsPeriodBounds(null),
            CaseFlowMode::SystemFlow,
        );
    }
}
