<?php

declare(strict_types=1);

namespace App\Statistics\Infrastructure\Query\Privacy;

use App\Statistics\Application\Contract\CasesPerHospitalReaderInterface;
use App\Statistics\Application\DTO\StatisticsDrawerFilter;
use App\Statistics\Application\DTO\StatisticsPeriodBounds;
use App\Statistics\Application\DTO\StatisticsScopeCriteria;
use App\Statistics\Application\Insights\InsightPopulationFilter;
use App\Statistics\Infrastructure\Query\IndicationDashboard\IndicationDashboardSqlFilter;
use App\Statistics\Infrastructure\Query\ProjectionDrawerFilterSql;
use App\Statistics\Infrastructure\Query\ProjectionResultCache;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * Cases per contributing hospital of one statistics result, with the same scope, period, drawer and population
 * conditions as the page (#1857). Top lists that only count cases with a joined entity pass that column as required.
 */
final readonly class CasesPerHospitalQuery implements CasesPerHospitalReaderInterface
{
    public function __construct(
        private Connection $connection,
        private ProjectionDrawerFilterSql $drawerFilterSql,
        private ProjectionResultCache $cache,
    ) {
    }

    #[\Override]
    public function fetch(
        StatisticsScopeCriteria $scope,
        StatisticsPeriodBounds $period,
        ?StatisticsDrawerFilter $drawer = null,
        ?InsightPopulationFilter $population = null,
        ?string $requiredColumn = null,
    ): array {
        // #2317: every privacy-checked list of a page asks again, mostly for the same population.
        return $this->cache->get(
            'cases_per_hospital',
            [$this->cache->periodKey($period->from, $period->toExclusive), $scope, $drawer, $population, $requiredColumn],
            fn (): array => $this->compute($scope, $period, $drawer, $population, $requiredColumn),
        );
    }

    /**
     * @return array<int, int>
     */
    private function compute(
        StatisticsScopeCriteria $scope,
        StatisticsPeriodBounds $period,
        ?StatisticsDrawerFilter $drawer,
        ?InsightPopulationFilter $population,
        ?string $requiredColumn,
    ): array {
        [$where, $params, $types] = IndicationDashboardSqlFilter::buildScopePeriodWhere($period->from, $period->toExclusive, $scope);
        $conditions = [$where];

        if ($drawer instanceof StatisticsDrawerFilter) {
            [$drawerConditions, $drawerParams] = $this->drawerFilterSql->apply($drawer);
            array_push($conditions, ...$drawerConditions);
            $params += $drawerParams;
        }

        if ($population instanceof InsightPopulationFilter) {
            $conditions[] = $population->isEmpty() ? '1 = 0' : $population->sqlInPredicate('privacy_population_ids');
            $params['privacy_population_ids'] = $population->ids;
            $types['privacy_population_ids'] = ArrayParameterType::INTEGER;
        }

        if (null !== $requiredColumn) {
            if (1 !== preg_match('/^[a-z][a-z0-9_]*$/', $requiredColumn)) {
                throw new \InvalidArgumentException(sprintf('Invalid projection column "%s".', $requiredColumn));
            }
            $conditions[] = $requiredColumn.' IS NOT NULL';
        }

        $rows = $this->connection->fetchAllKeyValue(
            sprintf('SELECT hospital_id, COUNT(*) FROM allocation_stats_projection WHERE %s GROUP BY hospital_id', implode(' AND ', $conditions)),
            $params,
            $types,
        );

        $cases = [];
        foreach ($rows as $hospitalId => $count) {
            $cases[(int) $hospitalId] = (int) $count;
        }

        return $cases;
    }
}
