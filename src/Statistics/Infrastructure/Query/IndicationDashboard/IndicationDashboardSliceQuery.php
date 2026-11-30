<?php

declare(strict_types=1);

namespace App\Statistics\Infrastructure\Query\IndicationDashboard;

use App\Statistics\Application\DTO\StatisticsDrawerFilter;
use App\Statistics\Application\DTO\StatisticsScopeCriteria;
use App\Statistics\Application\Insights\InsightPopulationFilter;
use App\Statistics\Application\Mapping\AllocationStatsGenderProjectionCode;
use App\Statistics\Application\Mapping\StatisticsAgeGroupBucketSql;
use App\Statistics\Application\Mapping\StatisticsTransportTimeBucketSql;
use App\Statistics\Application\TimeSeries\TimeSeriesAxisFiller;
use App\Statistics\Application\TimeSeries\TimeSeriesGrain;
use App\Statistics\Infrastructure\Query\IndicationDashboard\Dto\IndicationDashboardSliceData;
use App\Statistics\Infrastructure\Query\Privacy\HospitalIdList;
use App\Statistics\Infrastructure\Query\Privacy\SliceBranchSql;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * Single-scan aggregation for dashboard slice dimensions of a selected population.
 *
 * @see docs/04-features/statistics/indication-dashboard-performance.md
 */
final readonly class IndicationDashboardSliceQuery
{
    public function __construct(
        private Connection $connection,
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
        TimeSeriesGrain $timeSeriesGrain = TimeSeriesGrain::Month,
        ?StatisticsDrawerFilter $drawerFilter = null,
        bool $withHospitals = false,
    ): IndicationDashboardSliceData {
        $population = $indicationIds instanceof InsightPopulationFilter
            ? $indicationIds
            : InsightPopulationFilter::indications($indicationIds);

        if ($population->isEmpty()) {
            return IndicationDashboardSliceData::empty();
        }

        if (\is_array($scope->hospitalIds) && [] === $scope->hospitalIds) {
            return IndicationDashboardSliceData::empty();
        }

        [$where, $params, $types] = IndicationDashboardSqlFilter::buildScopePeriodWhere($from, $toExclusive, $scope, drawerFilter: $drawerFilter);
        $types['subject_ids'] = ArrayParameterType::INTEGER;
        $params['subject_ids'] = $population->ids;
        $subjectPredicate = $population->sqlInPredicate();

        $ageBucketCase = StatisticsAgeGroupBucketSql::CASE_EXPRESSION;
        $transportBucketCase = StatisticsTransportTimeBucketSql::CASE_EXPRESSION;
        $maleCode = AllocationStatsGenderProjectionCode::Male->value;
        $femaleCode = AllocationStatsGenderProjectionCode::Female->value;
        $otherCode = AllocationStatsGenderProjectionCode::Other->value;

        $timeSeriesColumns = ['y' => 'created_year', 'm' => 'created_month'];
        if (TimeSeriesGrain::Day === $timeSeriesGrain) {
            $timeSeriesColumns['d'] = 'created_day';
        }
        $genderCase = "CASE gender_code WHEN {$maleCode} THEN 'male' WHEN {$femaleCode} THEN 'female' WHEN {$otherCode} THEN 'other' ELSE 'unknown' END";
        $unions = implode("\nUNION ALL\n", [
            SliceBranchSql::sql('gender', ['gender' => $genderCase], ['gender'], $withHospitals),
            SliceBranchSql::sql('time_series', $timeSeriesColumns, ['y::text', 'm::text', isset($timeSeriesColumns['d']) ? 'd::text' : 'NULL::text'], $withHospitals),
            SliceBranchSql::sql('age_group', ['bucket' => $ageBucketCase], ['bucket'], $withHospitals),
            SliceBranchSql::sql('transport_time', ['bucket' => $transportBucketCase], ['bucket'], $withHospitals),
            SliceBranchSql::sql('day_time_heatmap', ['w' => 'created_weekday', 'b' => 'day_time_bucket_code'], ['w::text', 'b::text'], $withHospitals),
            SliceBranchSql::sql('shift_heatmap', ['w' => 'created_weekday', 'b' => 'shift_bucket_code'], ['w::text', 'b::text'], $withHospitals),
        ]);

        $sql = <<<SQL
WITH slice AS (
    SELECT
        hospital_id,
        created_year,
        created_month,
        created_day,
        gender_code,
        age,
        transport_time_minutes,
        created_weekday,
        day_time_bucket_code,
        shift_bucket_code
    FROM allocation_stats_projection
    WHERE {$where} AND {$subjectPredicate}
)
{$unions}
SQL;

        /** @var list<array{slice_kind:string,dim1:?string,dim2:?string,dim3:?string,count:int|string,hospitals:?string}> $rows */
        $rows = $this->connection->fetchAllAssociative($sql, $params, $types);

        return $this->parseRows($rows, $timeSeriesGrain, $withHospitals);
    }

    /**
     * @param list<array{slice_kind:string,dim1:?string,dim2:?string,dim3:?string,count:int|string,hospitals:?string}> $rows
     */
    private function parseRows(array $rows, TimeSeriesGrain $grain, bool $withHospitals): IndicationDashboardSliceData
    {
        $hospitalsByCell = [];
        $monthlyRows = [];
        /** @var array{male: int, female: int, other: int, unknown: int} $genderCounts */
        $genderCounts = ['male' => 0, 'female' => 0, 'other' => 0, 'unknown' => 0];
        $ageGroupCounts = [];
        $transportTimeBucketCounts = [];
        $dayTimeHeatmapCells = [];
        $shiftHeatmapCells = [];

        foreach ($rows as $row) {
            $count = (int) $row['count'];
            $kind = $row['slice_kind'];
            $dim1 = $row['dim1'] ?? '';
            $dim2 = $row['dim2'] ?? '';
            $dim3 = $row['dim3'] ?? '';

            $cellKey = match ($kind) {
                'gender' => 'gender.'.$dim1,
                'time_series' => 'time_series.'.TimeSeriesAxisFiller::isoKeyFromRow($this->timeSeriesRow($dim1, $dim2, $dim3, $count), $grain),
                'age_group' => 'age_group.'.$dim1,
                'transport_time' => 'transport_time.'.$dim1,
                'day_time_heatmap' => 'day_time.'.$dim1.'.'.$dim2,
                'shift_heatmap' => 'shift.'.$dim1.'.'.$dim2,
                default => null,
            };
            if (null !== $cellKey && $withHospitals) {
                $hospitalsByCell[$cellKey] = HospitalIdList::parse($row['hospitals'] ?? null);
            }

            match ($kind) {
                'gender' => match ($dim1) {
                    'male', 'female', 'other', 'unknown' => $genderCounts[$dim1] = $count,
                    default => null,
                },
                'time_series' => $monthlyRows[] = $this->timeSeriesRow($dim1, $dim2, $dim3, $count),
                'age_group' => $ageGroupCounts[$dim1] = $count,
                'transport_time' => $transportTimeBucketCounts[$dim1] = $count,
                'day_time_heatmap' => $dayTimeHeatmapCells[] = [
                    'weekday' => (int) $dim1,
                    'dayTimeBucketCode' => (int) $dim2,
                    'count' => $count,
                ],
                'shift_heatmap' => $shiftHeatmapCells[] = [
                    'weekday' => (int) $dim1,
                    'shiftBucketCode' => (int) $dim2,
                    'count' => $count,
                ],
                default => null,
            };
        }

        usort(
            $monthlyRows,
            static fn (array $a, array $b): int => $a['year'] <=> $b['year']
                ?: $a['month'] <=> $b['month']
                ?: ($a['day'] ?? 0) <=> ($b['day'] ?? 0),
        );

        return new IndicationDashboardSliceData(
            $monthlyRows,
            $genderCounts,
            $ageGroupCounts,
            $transportTimeBucketCounts,
            $dayTimeHeatmapCells,
            $shiftHeatmapCells,
            $hospitalsByCell,
        );
    }

    /**
     * @return array{year:int,month:int,day?:int,count:int}
     */
    private function timeSeriesRow(string $year, string $month, string $day, int $count): array
    {
        if ('' !== $day) {
            return [
                'year' => (int) $year,
                'month' => (int) $month,
                'day' => (int) $day,
                'count' => $count,
            ];
        }

        return [
            'year' => (int) $year,
            'month' => (int) $month,
            'count' => $count,
        ];
    }
}
