<?php

declare(strict_types=1);

namespace App\Statistics\Application\SummarizedReport\TransportTimeProfile;

use App\Statistics\Application\DTO\StatisticsDrawerFilter;
use App\Statistics\Application\DTO\StatisticsPeriodBounds;
use App\Statistics\Application\DTO\StatisticsScopeCriteria;
use App\Statistics\Application\SummarizedReport\TransportTimeProfile\Dto\TransportTimeProfileSliceData;

interface TransportTimeProfileSliceQueryInterface
{
    public function fetch(
        StatisticsScopeCriteria $scope,
        StatisticsPeriodBounds $period,
        ?StatisticsDrawerFilter $drawerFilter = null,
    ): TransportTimeProfileSliceData;

    /**
     * The hospitals behind each cell of the profile (#1858), keyed "total", "unknown", "volume.<bucket>" and
     * "<dimension>.<bucket>.<code or id>" for gender, urgency, transport_type, physician, resus, cathlab (code "1"),
     * department, speciality and indication. Read only for restricted viewers.
     *
     * @return array<string, list<int>>
     */
    public function hospitalsByCell(
        StatisticsScopeCriteria $scope,
        StatisticsPeriodBounds $period,
        ?StatisticsDrawerFilter $drawerFilter = null,
    ): array;
}
