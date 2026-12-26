<?php

declare(strict_types=1);

namespace App\Statistics\Application\Overview;

use App\Allocation\Application\Contracts\HospitalDataSnapshotReaderInterface;
use App\Allocation\Application\DTO\MyHospitals\HospitalDataSnapshot;
use App\Statistics\AnalysisExplorer\Application\Comparison\ScopeHospitalIdsReaderInterface;
use App\Statistics\Application\DTO\StatisticsFilterScope;
use App\Statistics\Application\DTO\StatisticsPeriodBounds;
use App\Statistics\Application\DTO\StatisticsScopeCriteria;
use App\Statistics\Application\TimeSeries\DeliveredPeriods;
use App\Statistics\Application\TimeSeries\TimeSeriesDataLevel;
use App\Statistics\Application\TimeSeries\TimeSeriesDataLevelMap;
use App\Statistics\Application\TimeSeries\TimeSeriesGrain;
use Symfony\Component\DependencyInjection\Attribute\Target;

/**
 * Whether data is missing in the previous period, so that the overview leaves the comparison out (#3297).
 *
 * - One hospital and "My hospitals": every hospital with data in one of the two periods must have delivered the whole
 *   previous period.
 * - Larger scopes: each month needs data of at least one hospital. A stricter rule would leave out almost every
 *   comparison, and would tell that a single foreign hospital lacks data.
 */
final readonly class OverviewComparisonCoverage
{
    public function __construct(
        private ScopeHospitalIdsReaderInterface $scopeHospitalIds,
        #[Target('projection_cached')]
        private HospitalDataSnapshotReaderInterface $snapshots,
    ) {
    }

    public function lacksData(StatisticsFilterScope $filterScope, StatisticsScopeCriteria $scope, OverviewComparisonPeriod $period): bool
    {
        [$from, $to] = self::days($period->comparison);
        $hospitalIds = $this->scopeHospitalIds->hospitalIds($scope);
        $snapshots = [] === $hospitalIds ? [] : array_values($this->snapshots->read($hospitalIds));

        return match ($filterScope) {
            StatisticsFilterScope::Hospital, StatisticsFilterScope::MyHospitals => $this->aHospitalLacksDays($snapshots, $period, $from, $to),
            default => $this->aMonthHasNoData($snapshots, $from, $to),
        };
    }

    /**
     * Whether the viewer may read that data is missing: administrators, and viewers whose own hospitals make up the scope.
     *
     * @param list<int>|null $ownHospitalIds null for administrators
     */
    public function mayNameMissingData(StatisticsScopeCriteria $scope, ?array $ownHospitalIds): bool
    {
        return null === $ownHospitalIds || [] === array_diff($this->scopeHospitalIds->hospitalIds($scope), $ownHospitalIds);
    }

    /**
     * @param list<HospitalDataSnapshot> $snapshots
     */
    private function aHospitalLacksDays(array $snapshots, OverviewComparisonPeriod $period, \DateTimeImmutable $from, \DateTimeImmutable $to): bool
    {
        [, $primaryTo] = self::days($period->primary);
        $contributes = false;
        foreach ($snapshots as $snapshot) {
            $delivered = DeliveredPeriods::fromSnapshot($snapshot);
            if (!$delivered instanceof DeliveredPeriods || $delivered->lastDay < $from || $delivered->firstDay > $primaryTo) {
                continue;
            }
            $contributes = true;
            if (!$delivered->covers($from, $to)) {
                return true;
            }
        }

        return !$contributes;
    }

    /**
     * @param list<HospitalDataSnapshot> $snapshots
     */
    private function aMonthHasNoData(array $snapshots, \DateTimeImmutable $from, \DateTimeImmutable $to): bool
    {
        $levels = TimeSeriesDataLevelMap::fromSnapshots(TimeSeriesGrain::Month, $snapshots, false);
        for ($first = $from; $first <= $to; $first = $first->modify('first day of next month')) {
            if (TimeSeriesDataLevel::Missing === $levels->levelBetween($first, min($to, $first->modify('last day of this month')))) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{\DateTimeImmutable, \DateTimeImmutable} the first and the last day of a period of the resolver, which has both bounds
     */
    private static function days(StatisticsPeriodBounds $bounds): array
    {
        if (!$bounds->from instanceof \DateTimeImmutable || !$bounds->toExclusive instanceof \DateTimeImmutable) {
            throw new \LogicException('A compared period has a start and an end.');
        }

        return [$bounds->from->setTime(0, 0), $bounds->toExclusive->modify('-1 microsecond')->setTime(0, 0)];
    }
}
