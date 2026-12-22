<?php

declare(strict_types=1);

namespace App\Statistics\Infrastructure\Query\IndicationDashboard;

use App\Statistics\Application\DTO\StatisticsDrawerFilter;
use App\Statistics\Application\DTO\StatisticsScopeCriteria;
use App\Statistics\Application\Insights\InsightPopulationFilter;
use App\Statistics\Application\Mapping\AllocationStatsDayTimeBucketProjectionCode;
use App\Statistics\Application\Mapping\AllocationStatsGenderProjectionCode;
use App\Statistics\Application\Mapping\AllocationStatsTransportTypeProjectionCode;
use App\Statistics\Application\Mapping\AllocationStatsUrgencyProjectionCode;
use App\Statistics\Application\Mapping\StatisticsTransportTimeSql;
use App\Statistics\Infrastructure\Query\IndicationDashboard\Dto\IndicationDashboardMetricsRow;
use App\Statistics\Infrastructure\Query\Privacy\HospitalBreakdown;
use App\Statistics\Infrastructure\Query\ProjectionFeatureQuery;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * Fetches subject vs. baseline metrics using two targeted scans:
 * 1) scope totals (full scope filter), 2) subject slice (scope + population filter).
 * Additive baseline counts are derived as scope - subject.
 *
 * @see docs/04-features/statistics/indication-dashboard-performance.md
 */
final readonly class IndicationDashboardMetricsQuery
{
    public function __construct(
        private Connection $connection,
        private ProjectionFeatureQuery $projectionFeatureQuery,
    ) {
    }

    /**
     * @param list<int>|InsightPopulationFilter $indicationIds
     */
    public function fetch(
        array|InsightPopulationFilter $indicationIds,
        ?\DateTimeImmutable $from,
        ?\DateTimeImmutable $toExclusive,
        StatisticsScopeCriteria $scope,
        ?StatisticsDrawerFilter $drawerFilter = null,
    ): IndicationDashboardMetricsRow {
        $population = $indicationIds instanceof InsightPopulationFilter
            ? $indicationIds
            : InsightPopulationFilter::indications($indicationIds);

        if ($population->isEmpty()) {
            return $this->emptyRow();
        }

        if (\is_array($scope->hospitalIds) && [] === $scope->hospitalIds) {
            return $this->emptyRow();
        }

        $hasExtended = $this->projectionFeatureQuery->hasExtendedClinicalFeatureColumns();
        $shockFilter = $hasExtended ? 'is_shock = true' : 'false';
        $pregnantFilter = $hasExtended ? 'is_pregnant = true' : 'false';
        $workAccidentFilter = $hasExtended ? 'is_work_accident = true' : 'false';

        [$where, $params, $types] = IndicationDashboardSqlFilter::buildScopePeriodWhere($from, $toExclusive, $scope, drawerFilter: $drawerFilter);
        $types['subject_ids'] = ArrayParameterType::INTEGER;
        $params['subject_ids'] = $population->ids;

        $countSelect = $this->countMetricSelectSql(
            $shockFilter,
            $pregnantFilter,
            $workAccidentFilter,
        );

        $baselineMeanFilter = $population->sqlBaselinePredicate();
        $subjectPredicate = $population->sqlInPredicate();
        $meanTransport = StatisticsTransportTimeSql::meanPreciseMinutes();

        $scopeSql = <<<SQL
SELECT
    {$countSelect},
    PERCENTILE_CONT(0.5) WITHIN GROUP (ORDER BY age) FILTER (
        WHERE {$baselineMeanFilter} AND age IS NOT NULL
    ) AS median_age_baseline,
    {$meanTransport} FILTER (
        WHERE {$baselineMeanFilter}
    ) AS mean_transport_baseline
FROM allocation_stats_projection
WHERE {$where}
SQL;

        $scopeRow = $this->connection->fetchAssociative($scopeSql, $params, $types);
        if (false === $scopeRow) {
            return $this->emptyRow();
        }

        $indicationWhere = $where.' AND '.$subjectPredicate;
        $indicationSql = <<<SQL
SELECT
    {$countSelect},
    PERCENTILE_CONT(0.5) WITHIN GROUP (ORDER BY age) FILTER (WHERE age IS NOT NULL) AS median_age_indication,
    {$meanTransport} AS mean_transport_indication
FROM allocation_stats_projection
WHERE {$indicationWhere}
SQL;

        $indicationRow = $this->connection->fetchAssociative($indicationSql, $params, $types);
        if (false === $indicationRow) {
            return $this->emptyRow();
        }

        return $this->mergeRows($scopeRow, $indicationRow);
    }

    /**
     * The hospitals behind each count of {@see self::fetch()} (#1858), by count alias ("total", "cpr", "male", ...):
     * for the subject and for the baseline (scope minus subject, per hospital).
     *
     * @param list<int>|InsightPopulationFilter $indicationIds
     *
     * @return array{subject: array<string, list<int>>, baseline: array<string, list<int>>}
     */
    public function hospitalsByCell(
        array|InsightPopulationFilter $indicationIds,
        ?\DateTimeImmutable $from,
        ?\DateTimeImmutable $toExclusive,
        StatisticsScopeCriteria $scope,
        ?StatisticsDrawerFilter $drawerFilter = null,
    ): array {
        $population = $indicationIds instanceof InsightPopulationFilter
            ? $indicationIds
            : InsightPopulationFilter::indications($indicationIds);

        if ($population->isEmpty() || (\is_array($scope->hospitalIds) && [] === $scope->hospitalIds)) {
            return ['subject' => [], 'baseline' => []];
        }

        $hasExtended = $this->projectionFeatureQuery->hasExtendedClinicalFeatureColumns();
        $expressions = $this->countExpressions(
            $hasExtended ? 'is_shock = true' : 'false',
            $hasExtended ? 'is_pregnant = true' : 'false',
            $hasExtended ? 'is_work_accident = true' : 'false',
        );

        [$where, $params, $types] = IndicationDashboardSqlFilter::buildScopePeriodWhere($from, $toExclusive, $scope, drawerFilter: $drawerFilter);
        $types['subject_ids'] = ArrayParameterType::INTEGER;
        $params['subject_ids'] = $population->ids;

        $scopeCases = HospitalBreakdown::fetch($this->connection, $expressions, 'FROM allocation_stats_projection WHERE '.$where, $params, $types);
        $subjectCases = HospitalBreakdown::fetch(
            $this->connection,
            $expressions,
            'FROM allocation_stats_projection WHERE '.$where.' AND '.$population->sqlInPredicate(),
            $params,
            $types,
        );

        $baselineCases = [];
        foreach ($scopeCases as $alias => $casesByHospital) {
            $baselineCases[$alias] = [];
            foreach ($casesByHospital as $hospitalId => $cases) {
                $remaining = $cases - ($subjectCases[$alias][$hospitalId] ?? 0);
                if ($remaining > 0) {
                    $baselineCases[$alias][$hospitalId] = $remaining;
                }
            }
        }

        return [
            'subject' => HospitalBreakdown::hospitalIds($subjectCases),
            'baseline' => HospitalBreakdown::hospitalIds($baselineCases),
        ];
    }

    private function countMetricSelectSql(
        string $shockFilter,
        string $pregnantFilter,
        string $workAccidentFilter,
    ): string {
        $selects = [];
        foreach ($this->countExpressions($shockFilter, $pregnantFilter, $workAccidentFilter) as $alias => $expression) {
            $selects[] = sprintf('    %s::int AS %s', $expression, $alias);
        }

        return implode(",\n", $selects);
    }

    /**
     * @return array<string, string> count alias => SQL count expression
     */
    private function countExpressions(
        string $shockFilter,
        string $pregnantFilter,
        string $workAccidentFilter,
    ): array {
        $nightCode = AllocationStatsDayTimeBucketProjectionCode::Night->value;
        $maleCode = AllocationStatsGenderProjectionCode::Male->value;
        $femaleCode = AllocationStatsGenderProjectionCode::Female->value;
        $emergencyCode = AllocationStatsUrgencyProjectionCode::Emergency->value;
        $inpatientCode = AllocationStatsUrgencyProjectionCode::Inpatient->value;
        $outpatientCode = AllocationStatsUrgencyProjectionCode::Outpatient->value;
        $groundCode = AllocationStatsTransportTypeProjectionCode::Ground->value;
        $airCode = AllocationStatsTransportTypeProjectionCode::Air->value;

        return [
            'total' => 'COUNT(*)',
            'with_physician' => 'COUNT(*) FILTER (WHERE is_with_physician = true)',
            'resus' => 'COUNT(*) FILTER (WHERE requires_resus = true)',
            'cathlab' => 'COUNT(*) FILTER (WHERE requires_cathlab = true)',
            'urgency_emergency' => "COUNT(*) FILTER (WHERE urgency_code = {$emergencyCode})",
            'infectious' => 'COUNT(*) FILTER (WHERE infection_id IS NOT NULL)',
            'cpr' => 'COUNT(*) FILTER (WHERE is_cpr = true)',
            'ventilated' => 'COUNT(*) FILTER (WHERE is_ventilated = true)',
            'shock' => "COUNT(*) FILTER (WHERE {$shockFilter})",
            'pregnant' => "COUNT(*) FILTER (WHERE {$pregnantFilter})",
            'work_accident' => "COUNT(*) FILTER (WHERE {$workAccidentFilter})",
            'night_daytime' => "COUNT(*) FILTER (WHERE day_time_bucket_code = {$nightCode})",
            'weekend' => 'COUNT(*) FILTER (WHERE created_weekday IN (6, 7))',
            'age_80_plus' => 'COUNT(*) FILTER (WHERE age >= 80)',
            'male' => "COUNT(*) FILTER (WHERE gender_code = {$maleCode})",
            'female' => "COUNT(*) FILTER (WHERE gender_code = {$femaleCode})",
            'ground_transport' => "COUNT(*) FILTER (WHERE transport_type_code = {$groundCode})",
            'air_transport' => "COUNT(*) FILTER (WHERE transport_type_code = {$airCode})",
            'urgency_inpatient' => "COUNT(*) FILTER (WHERE urgency_code = {$inpatientCode})",
            'urgency_outpatient' => "COUNT(*) FILTER (WHERE urgency_code = {$outpatientCode})",
            // The values the median age and the mean transport time rest on (#2869).
            'age_valid' => 'COUNT(*) FILTER (WHERE age IS NOT NULL)',
            'transport_valid' => sprintf('COUNT(*) FILTER (WHERE %s)', StatisticsTransportTimeSql::validCondition()),
        ];
    }

    /**
     * @param array<string, mixed> $scopeRow
     * @param array<string, mixed> $indicationRow
     */
    private function mergeRows(array $scopeRow, array $indicationRow): IndicationDashboardMetricsRow
    {
        $countKeys = [
            'total',
            'with_physician',
            'resus',
            'cathlab',
            'urgency_emergency',
            'infectious',
            'cpr',
            'ventilated',
            'shock',
            'pregnant',
            'work_accident',
            'night_daytime',
            'weekend',
            'age_80_plus',
            'male',
            'female',
            'ground_transport',
            'air_transport',
            'urgency_inpatient',
            'urgency_outpatient',
            'age_valid',
            'transport_valid',
        ];

        $counts = [];
        foreach ($countKeys as $key) {
            $scopeValue = (int) ($scopeRow[$key] ?? 0);
            $indicationValue = (int) ($indicationRow[$key] ?? 0);
            $counts[$key.'_indication'] = $indicationValue;
            $counts[$key.'_baseline'] = max(0, $scopeValue - $indicationValue);
        }

        return new IndicationDashboardMetricsRow(
            $counts['total_indication'],
            $counts['total_baseline'],
            $counts['with_physician_indication'],
            $counts['with_physician_baseline'],
            $counts['resus_indication'],
            $counts['resus_baseline'],
            $counts['cathlab_indication'],
            $counts['cathlab_baseline'],
            $counts['urgency_emergency_indication'],
            $counts['urgency_emergency_baseline'],
            $counts['infectious_indication'],
            $counts['infectious_baseline'],
            $counts['cpr_indication'],
            $counts['cpr_baseline'],
            $counts['ventilated_indication'],
            $counts['ventilated_baseline'],
            $counts['shock_indication'],
            $counts['shock_baseline'],
            $counts['pregnant_indication'],
            $counts['pregnant_baseline'],
            $counts['work_accident_indication'],
            $counts['work_accident_baseline'],
            $counts['night_daytime_indication'],
            $counts['night_daytime_baseline'],
            $counts['weekend_indication'],
            $counts['weekend_baseline'],
            $counts['age_80_plus_indication'],
            $counts['age_80_plus_baseline'],
            $counts['male_indication'],
            $counts['male_baseline'],
            $counts['female_indication'],
            $counts['female_baseline'],
            $this->toFloatOrNull($indicationRow['median_age_indication'] ?? null),
            $this->toFloatOrNull($scopeRow['median_age_baseline'] ?? null),
            $this->toFloatOrNull($indicationRow['mean_transport_indication'] ?? null),
            $this->toFloatOrNull($scopeRow['mean_transport_baseline'] ?? null),
            $counts['ground_transport_indication'],
            $counts['ground_transport_baseline'],
            $counts['air_transport_indication'],
            $counts['air_transport_baseline'],
            $counts['urgency_inpatient_indication'],
            $counts['urgency_inpatient_baseline'],
            $counts['urgency_outpatient_indication'],
            $counts['urgency_outpatient_baseline'],
            $counts['age_valid_indication'],
            $counts['age_valid_baseline'],
            $counts['transport_valid_indication'],
            $counts['transport_valid_baseline'],
        );
    }

    private function emptyRow(): IndicationDashboardMetricsRow
    {
        return new IndicationDashboardMetricsRow(
            0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0,
            null, null, null, null,
            0, 0, 0, 0, 0, 0, 0, 0,
        );
    }

    private function toFloatOrNull(mixed $value): ?float
    {
        if (null === $value || '' === $value) {
            return null;
        }

        return (float) $value;
    }
}
