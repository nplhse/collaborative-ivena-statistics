<?php

declare(strict_types=1);

namespace App\Statistics\ClosedDepartmentAssignments\Infrastructure\Query;

use App\Statistics\Application\DTO\StatisticsDrawerFilter;
use App\Statistics\Application\DTO\StatisticsScopeCriteria;
use App\Statistics\Application\Mapping\AllocationStatsGenderProjectionCode;
use App\Statistics\Application\Mapping\AllocationStatsUrgencyProjectionCode;
use App\Statistics\Application\Mapping\DepartmentWasClosedSql;
use App\Statistics\Application\Mapping\StatisticsTransportTimeBucketSql;
use App\Statistics\Application\Mapping\StatisticsTransportTimeSql;
use App\Statistics\ClosedDepartmentAssignments\Infrastructure\Query\Dto\ClosedDepartmentMetricsRow;
use App\Statistics\Infrastructure\Query\IndicationDashboard\IndicationDashboardSqlFilter;
use App\Statistics\Infrastructure\Query\Privacy\HospitalBreakdown;
use App\Statistics\Infrastructure\Query\ProjectionDrawerFilterSql;
use App\Statistics\Infrastructure\Query\ProjectionResultCache;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * Every result is cached until the projection changes (#3205); the period is keyed by its first and last projection row.
 */
final readonly class ClosedDepartmentMetricsQuery
{
    public function __construct(
        private Connection $connection,
        private ProjectionResultCache $cache,
    ) {
    }

    public function fetchKpis(
        ?\DateTimeImmutable $from,
        ?\DateTimeImmutable $toExclusive,
        StatisticsScopeCriteria $scope,
        ?StatisticsDrawerFilter $drawerFilter = null,
    ): ClosedDepartmentMetricsRow {
        if (\is_array($scope->hospitalIds) && [] === $scope->hospitalIds) {
            return ClosedDepartmentMetricsRow::empty();
        }

        return $this->cache->get(
            'closed_department_kpis',
            [$this->cache->periodKey($from, $toExclusive), $scope, $drawerFilter],
            fn (): ClosedDepartmentMetricsRow => $this->computeKpis($from, $toExclusive, $scope, $drawerFilter),
        );
    }

    private function computeKpis(
        ?\DateTimeImmutable $from,
        ?\DateTimeImmutable $toExclusive,
        StatisticsScopeCriteria $scope,
        ?StatisticsDrawerFilter $drawerFilter,
    ): ClosedDepartmentMetricsRow {
        [$where, $params, $types] = $this->scopePeriodWhere($from, $toExclusive, $scope, $drawerFilter);
        $closed = DepartmentWasClosedSql::closed();
        $mean = StatisticsTransportTimeSql::meanPreciseMinutes();
        $validTransport = StatisticsTransportTimeSql::validCondition();

        $sql = <<<SQL
SELECT
    COUNT(*)::int AS total_count,
    COUNT(*) FILTER (WHERE {$closed})::int AS closed_count,
    COUNT(DISTINCT department_id) FILTER (WHERE {$closed})::int AS closed_department_count,
    COUNT(DISTINCT department_id)::int AS total_department_count,
    {$mean} FILTER (WHERE {$closed}) AS closed_mean_transport,
    COUNT(*) FILTER (WHERE {$closed} AND {$validTransport})::int AS closed_transport_valid
FROM allocation_stats_projection
WHERE {$where}
SQL;

        $row = $this->connection->fetchAssociative($sql, $params, $types);
        if (false === $row) {
            return ClosedDepartmentMetricsRow::empty();
        }

        return ClosedDepartmentMetricsRow::fromKpis(
            (int) ($row['total_count'] ?? 0),
            (int) ($row['closed_count'] ?? 0),
            (int) ($row['closed_department_count'] ?? 0),
            (int) ($row['total_department_count'] ?? 0),
            $this->toFloatOrNull($row['closed_mean_transport'] ?? null),
            (int) ($row['closed_transport_valid'] ?? 0),
        );
    }

    /**
     * The hospitals behind the counts of {@see self::fetch()} (#1858): "total", "closed", "regular" and
     * "closed.<cell>" / "regular.<cell>" for "urgency.<code>", "gender.male|female|other", "with_physician", "resus",
     * "cathlab", "cpr", "ventilated", "shock", "pregnant" and "transport_valid", and "closed.transport.<bucket>" /
     * "all.transport.<bucket>" for the transport-time buckets of the closed and of all assignments (#2966).
     *
     * @return array<string, list<int>>
     */
    public function hospitalsByCell(
        ?\DateTimeImmutable $from,
        ?\DateTimeImmutable $toExclusive,
        StatisticsScopeCriteria $scope,
        ?StatisticsDrawerFilter $drawerFilter = null,
    ): array {
        if (\is_array($scope->hospitalIds) && [] === $scope->hospitalIds) {
            return [];
        }

        return $this->cache->get(
            'closed_department_metrics_hospitals',
            [$this->cache->periodKey($from, $toExclusive), $scope, $drawerFilter],
            fn (): array => $this->computeHospitalsByCell($from, $toExclusive, $scope, $drawerFilter),
        );
    }

    /**
     * @return array<string, list<int>>
     */
    private function computeHospitalsByCell(
        ?\DateTimeImmutable $from,
        ?\DateTimeImmutable $toExclusive,
        StatisticsScopeCriteria $scope,
        ?StatisticsDrawerFilter $drawerFilter,
    ): array {
        [$where, $params, $types] = $this->scopePeriodWhere($from, $toExclusive, $scope, $drawerFilter);
        $cells = [
            'urgency.'.AllocationStatsUrgencyProjectionCode::Emergency->value => 'urgency_code = '.AllocationStatsUrgencyProjectionCode::Emergency->value,
            'urgency.'.AllocationStatsUrgencyProjectionCode::Inpatient->value => 'urgency_code = '.AllocationStatsUrgencyProjectionCode::Inpatient->value,
            'urgency.'.AllocationStatsUrgencyProjectionCode::Outpatient->value => 'urgency_code = '.AllocationStatsUrgencyProjectionCode::Outpatient->value,
            'gender.male' => 'gender_code = '.AllocationStatsGenderProjectionCode::Male->value,
            'gender.female' => 'gender_code = '.AllocationStatsGenderProjectionCode::Female->value,
            'gender.other' => 'gender_code = '.AllocationStatsGenderProjectionCode::Other->value,
            'with_physician' => 'is_with_physician = true',
            'resus' => 'requires_resus = true',
            'cathlab' => 'requires_cathlab = true',
            'cpr' => 'is_cpr = true',
            'ventilated' => 'is_ventilated = true',
            'shock' => 'is_shock = true',
            'pregnant' => 'is_pregnant = true',
            // The values of the mean transport time of each side (#2869).
            'transport_valid' => StatisticsTransportTimeSql::validCondition(),
        ];
        $expressions = [
            'total' => 'COUNT(*)',
            'closed' => sprintf('COUNT(*) FILTER (WHERE %s)', DepartmentWasClosedSql::closed()),
            'regular' => sprintf('COUNT(*) FILTER (WHERE %s)', DepartmentWasClosedSql::regular()),
        ];
        foreach (['closed' => DepartmentWasClosedSql::closed(), 'regular' => DepartmentWasClosedSql::regular()] as $side => $sideCondition) {
            foreach ($cells as $key => $condition) {
                $expressions[$side.'.'.$key] = sprintf('COUNT(*) FILTER (WHERE %s AND %s)', $sideCondition, $condition);
            }
        }
        foreach ([...StatisticsTransportTimeBucketSql::DISPLAY_BUCKET_KEYS, 'unknown'] as $bucket) {
            $condition = sprintf("(%s) = '%s'", StatisticsTransportTimeBucketSql::CASE_EXPRESSION, $bucket);
            $expressions['closed.transport.'.$bucket] = sprintf('COUNT(*) FILTER (WHERE %s AND %s)', DepartmentWasClosedSql::closed(), $condition);
            $expressions['all.transport.'.$bucket] = sprintf('COUNT(*) FILTER (WHERE %s)', $condition);
        }

        return HospitalBreakdown::hospitalIds(HospitalBreakdown::fetch(
            $this->connection,
            $expressions,
            'FROM allocation_stats_projection WHERE '.$where,
            $params,
            $types,
        ));
    }

    public function fetch(
        ?\DateTimeImmutable $from,
        ?\DateTimeImmutable $toExclusive,
        StatisticsScopeCriteria $scope,
        ?StatisticsDrawerFilter $drawerFilter = null,
    ): ClosedDepartmentMetricsRow {
        if (\is_array($scope->hospitalIds) && [] === $scope->hospitalIds) {
            return ClosedDepartmentMetricsRow::empty();
        }

        return $this->cache->get(
            'closed_department_metrics',
            [$this->cache->periodKey($from, $toExclusive), $scope, $drawerFilter],
            fn (): ClosedDepartmentMetricsRow => $this->compute($from, $toExclusive, $scope, $drawerFilter),
        );
    }

    private function compute(
        ?\DateTimeImmutable $from,
        ?\DateTimeImmutable $toExclusive,
        StatisticsScopeCriteria $scope,
        ?StatisticsDrawerFilter $drawerFilter,
    ): ClosedDepartmentMetricsRow {
        [$where, $params, $types] = $this->scopePeriodWhere($from, $toExclusive, $scope, $drawerFilter);

        $closed = DepartmentWasClosedSql::closed();
        $regular = DepartmentWasClosedSql::regular();
        $sk1 = AllocationStatsUrgencyProjectionCode::Emergency->value;
        $sk2 = AllocationStatsUrgencyProjectionCode::Inpatient->value;
        $sk3 = AllocationStatsUrgencyProjectionCode::Outpatient->value;
        $male = AllocationStatsGenderProjectionCode::Male->value;
        $female = AllocationStatsGenderProjectionCode::Female->value;
        $other = AllocationStatsGenderProjectionCode::Other->value;
        $mean = StatisticsTransportTimeSql::meanPreciseMinutes();
        $validTransport = StatisticsTransportTimeSql::validCondition();

        $sql = <<<SQL
SELECT
    COUNT(*)::int AS total_count,
    COUNT(*) FILTER (WHERE {$closed})::int AS closed_count,
    COUNT(*) FILTER (WHERE {$regular})::int AS regular_count,
    COUNT(DISTINCT department_id) FILTER (WHERE {$closed})::int AS closed_department_count,
    COUNT(DISTINCT department_id)::int AS total_department_count,
    COUNT(*) FILTER (WHERE {$closed} AND urgency_code = {$sk1})::int AS closed_sk1,
    COUNT(*) FILTER (WHERE {$regular} AND urgency_code = {$sk1})::int AS regular_sk1,
    COUNT(*) FILTER (WHERE {$closed} AND urgency_code = {$sk2})::int AS closed_sk2,
    COUNT(*) FILTER (WHERE {$regular} AND urgency_code = {$sk2})::int AS regular_sk2,
    COUNT(*) FILTER (WHERE {$closed} AND urgency_code = {$sk3})::int AS closed_sk3,
    COUNT(*) FILTER (WHERE {$regular} AND urgency_code = {$sk3})::int AS regular_sk3,
    COUNT(*) FILTER (WHERE {$closed} AND gender_code = {$male})::int AS closed_male,
    COUNT(*) FILTER (WHERE {$regular} AND gender_code = {$male})::int AS regular_male,
    COUNT(*) FILTER (WHERE {$closed} AND gender_code = {$female})::int AS closed_female,
    COUNT(*) FILTER (WHERE {$regular} AND gender_code = {$female})::int AS regular_female,
    COUNT(*) FILTER (WHERE {$closed} AND gender_code = {$other})::int AS closed_other,
    COUNT(*) FILTER (WHERE {$regular} AND gender_code = {$other})::int AS regular_other,
    COUNT(*) FILTER (WHERE {$closed} AND is_with_physician = true)::int AS closed_with_physician,
    COUNT(*) FILTER (WHERE {$regular} AND is_with_physician = true)::int AS regular_with_physician,
    COUNT(*) FILTER (WHERE {$closed} AND requires_resus = true)::int AS closed_resus,
    COUNT(*) FILTER (WHERE {$regular} AND requires_resus = true)::int AS regular_resus,
    COUNT(*) FILTER (WHERE {$closed} AND requires_cathlab = true)::int AS closed_cathlab,
    COUNT(*) FILTER (WHERE {$regular} AND requires_cathlab = true)::int AS regular_cathlab,
    COUNT(*) FILTER (WHERE {$closed} AND is_cpr = true)::int AS closed_cpr,
    COUNT(*) FILTER (WHERE {$regular} AND is_cpr = true)::int AS regular_cpr,
    COUNT(*) FILTER (WHERE {$closed} AND is_ventilated = true)::int AS closed_ventilated,
    COUNT(*) FILTER (WHERE {$regular} AND is_ventilated = true)::int AS regular_ventilated,
    COUNT(*) FILTER (WHERE {$closed} AND is_shock = true)::int AS closed_shock,
    COUNT(*) FILTER (WHERE {$regular} AND is_shock = true)::int AS regular_shock,
    COUNT(*) FILTER (WHERE {$closed} AND is_pregnant = true)::int AS closed_pregnant,
    COUNT(*) FILTER (WHERE {$regular} AND is_pregnant = true)::int AS regular_pregnant,
    {$mean} FILTER (WHERE {$closed}) AS closed_mean_transport,
    {$mean} FILTER (WHERE {$regular}) AS regular_mean_transport,
    COUNT(*) FILTER (WHERE {$closed} AND {$validTransport})::int AS closed_transport_valid,
    COUNT(*) FILTER (WHERE {$regular} AND {$validTransport})::int AS regular_transport_valid
FROM allocation_stats_projection
WHERE {$where}
SQL;

        $row = $this->connection->fetchAssociative($sql, $params, $types);
        if (false === $row) {
            return ClosedDepartmentMetricsRow::empty();
        }

        return new ClosedDepartmentMetricsRow(
            (int) ($row['total_count'] ?? 0),
            (int) ($row['closed_count'] ?? 0),
            (int) ($row['regular_count'] ?? 0),
            (int) ($row['closed_department_count'] ?? 0),
            (int) ($row['total_department_count'] ?? 0),
            (int) ($row['closed_sk1'] ?? 0),
            (int) ($row['regular_sk1'] ?? 0),
            (int) ($row['closed_sk2'] ?? 0),
            (int) ($row['regular_sk2'] ?? 0),
            (int) ($row['closed_sk3'] ?? 0),
            (int) ($row['regular_sk3'] ?? 0),
            (int) ($row['closed_male'] ?? 0),
            (int) ($row['regular_male'] ?? 0),
            (int) ($row['closed_female'] ?? 0),
            (int) ($row['regular_female'] ?? 0),
            (int) ($row['closed_other'] ?? 0),
            (int) ($row['regular_other'] ?? 0),
            (int) ($row['closed_with_physician'] ?? 0),
            (int) ($row['regular_with_physician'] ?? 0),
            (int) ($row['closed_resus'] ?? 0),
            (int) ($row['regular_resus'] ?? 0),
            (int) ($row['closed_cathlab'] ?? 0),
            (int) ($row['regular_cathlab'] ?? 0),
            (int) ($row['closed_cpr'] ?? 0),
            (int) ($row['regular_cpr'] ?? 0),
            (int) ($row['closed_ventilated'] ?? 0),
            (int) ($row['regular_ventilated'] ?? 0),
            (int) ($row['closed_shock'] ?? 0),
            (int) ($row['regular_shock'] ?? 0),
            (int) ($row['closed_pregnant'] ?? 0),
            (int) ($row['regular_pregnant'] ?? 0),
            $this->toFloatOrNull($row['closed_mean_transport'] ?? null),
            $this->toFloatOrNull($row['regular_mean_transport'] ?? null),
            (int) ($row['closed_transport_valid'] ?? 0),
            (int) ($row['regular_transport_valid'] ?? 0),
        );
    }

    /**
     * @return array{0: string, 1: array<string, mixed>, 2: array<string, ArrayParameterType>}
     */
    private function scopePeriodWhere(
        ?\DateTimeImmutable $from,
        ?\DateTimeImmutable $toExclusive,
        StatisticsScopeCriteria $scope,
        ?StatisticsDrawerFilter $drawerFilter,
    ): array {
        [$where, $params, $types] = IndicationDashboardSqlFilter::buildScopePeriodWhere($from, $toExclusive, $scope);
        if (!$drawerFilter instanceof StatisticsDrawerFilter || !$drawerFilter->isActive()) {
            return [$where, $params, $types];
        }

        [$drawerConditions, $drawerParams] = new ProjectionDrawerFilterSql()->apply($drawerFilter);

        return [implode(' AND ', [$where, ...$drawerConditions]), [...$params, ...$drawerParams], $types];
    }

    private function toFloatOrNull(mixed $value): ?float
    {
        if (null === $value || '' === $value) {
            return null;
        }

        return (float) $value;
    }
}
