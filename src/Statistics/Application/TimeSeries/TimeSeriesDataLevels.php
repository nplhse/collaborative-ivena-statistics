<?php

declare(strict_types=1);

namespace App\Statistics\Application\TimeSeries;

use App\Allocation\Application\Contracts\HospitalDataSnapshotReaderInterface;
use App\Statistics\AnalysisExplorer\Application\Comparison\ScopeHospitalIdsReaderInterface;
use App\Statistics\Application\CellSuppression\CellSuppressionContext;
use App\Statistics\Application\DTO\StatisticsPeriodBounds;
use App\Statistics\Application\DTO\StatisticsScopeCriteria;
use Symfony\Component\DependencyInjection\Attribute\Target;

/**
 * Data levels of the time series of a scope (#2997). The levels show partial points only to viewers who may see the
 * data of every hospital of the scope: administrators and viewers whose own hospitals make up the whole scope.
 */
final readonly class TimeSeriesDataLevels
{
    public function __construct(
        private ScopeHospitalIdsReaderInterface $scopeHospitalIds,
        #[Target('projection_cached')]
        private HospitalDataSnapshotReaderInterface $snapshots,
    ) {
    }

    public function forScope(StatisticsScopeCriteria $scope, TimeSeriesGrain $grain, ?CellSuppressionContext $cells): TimeSeriesDataLevelMap
    {
        $hospitalIds = $this->scopeHospitalIds->hospitalIds($scope);
        $own = $cells?->ownHospitalIds;
        $detailed = $cells instanceof CellSuppressionContext
            && (null === $own || [] === array_diff($hospitalIds, $own));

        return TimeSeriesDataLevelMap::fromSnapshots(
            $grain,
            [] === $hospitalIds ? [] : array_values($this->snapshots->read($hospitalIds)),
            $detailed,
        );
    }

    /**
     * Whether the case count of the scope and period gets the mark "incomplete" for this viewer (#2996).
     */
    public function isIncomplete(StatisticsScopeCriteria $scope, StatisticsPeriodBounds $period, CellSuppressionContext $cells): bool
    {
        return $this->forScope($scope, TimeSeriesGrain::Month, $cells)->isIncomplete($period);
    }
}
