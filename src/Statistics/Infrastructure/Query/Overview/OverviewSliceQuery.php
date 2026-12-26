<?php

declare(strict_types=1);

namespace App\Statistics\Infrastructure\Query\Overview;

use App\Statistics\Application\DTO\StatisticsDrawerFilter;
use App\Statistics\Application\DTO\StatisticsPeriodBounds;
use App\Statistics\Application\Mapping\StatisticsTransportTimeBucketSql;
use App\Statistics\Application\TimeSeries\TimeSeriesAxisFiller;
use App\Statistics\Application\TimeSeries\TimeSeriesGrain;
use App\Statistics\Infrastructure\Query\Overview\Dto\OverviewSliceData;
use App\Statistics\Infrastructure\Query\Privacy\HospitalIdList;
use App\Statistics\Infrastructure\Query\Privacy\SliceBranchSql;
use App\Statistics\Infrastructure\Query\ProjectionResultCache;
use Doctrine\DBAL\Connection;

final readonly class OverviewSliceQuery
{
    public function __construct(
        private Connection $connection,
        private ProjectionResultCache $cache,
    ) {
    }

    /**
     * Cached until the projection changes (#3205); the period is keyed by its first and last projection row.
     *
     * @param bool $withHospitals whether to read the hospitals behind each cell (#1858), only for restricted viewers
     */
    public function __invoke(OverviewQueryCriteria $criteria, bool $withHospitals = false): OverviewSliceData
    {
        if ($criteria->hasEmptyHospitalScope()) {
            return OverviewSliceData::empty();
        }

        return $this->cache->get(
            'overview_slice',
            $this->compute(...),
            [
                new StatisticsPeriodBounds($criteria->from, $criteria->toExclusive),
                $criteria->hospitalIds,
                $criteria->dispatchAreaId,
                $criteria->drawerFilter,
                $criteria->timeSeriesGrain,
                $withHospitals,
            ],
        );
    }

    /**
     * @param list<int>|null $hospitalIds
     */
    private function compute(StatisticsPeriodBounds $period, ?array $hospitalIds, ?int $dispatchAreaId, ?StatisticsDrawerFilter $drawerFilter, TimeSeriesGrain $timeSeriesGrain, bool $withHospitals): OverviewSliceData
    {
        $criteria = OverviewQueryCriteria::fromPeriodBounds($period, $hospitalIds, $dispatchAreaId, drawerFilter: $drawerFilter);
        [$where, $params] = OverviewProjectionSqlFilter::buildWhereClause($criteria);
        $transportBucketCase = StatisticsTransportTimeBucketSql::CASE_EXPRESSION;

        $timeSeriesColumns = ['y' => 'created_year', 'm' => 'created_month'];
        if (TimeSeriesGrain::Day === $timeSeriesGrain) {
            $timeSeriesColumns['d'] = 'created_day';
        }
        $branches = [
            SliceBranchSql::sql(
                'time_series',
                $timeSeriesColumns,
                ['y::text', 'm::text', isset($timeSeriesColumns['d']) ? 'd::text' : 'NULL::text'],
                $withHospitals,
            ),
            SliceBranchSql::sql('transport_time', ['bucket' => $transportBucketCase], ['bucket'], $withHospitals),
            SliceBranchSql::sql('transport_type', ['code' => 'transport_type_code'], ['code::text'], $withHospitals, 'transport_type_code IS NOT NULL'),
            SliceBranchSql::sql('day_time_heatmap', ['w' => 'created_weekday', 'b' => 'day_time_bucket_code'], ['w::text', 'b::text'], $withHospitals),
            SliceBranchSql::sql('shift_heatmap', ['w' => 'created_weekday', 'b' => 'shift_bucket_code'], ['w::text', 'b::text'], $withHospitals),
        ];
        $unions = implode("\nUNION ALL\n", $branches);

        $sql = <<<SQL
WITH slice AS (
    SELECT
        hospital_id,
        created_year,
        created_month,
        created_day,
        transport_time_minutes,
        transport_type_code,
        created_weekday,
        day_time_bucket_code,
        shift_bucket_code
    FROM allocation_stats_projection
    WHERE {$where}
)
{$unions}
SQL;

        /** @var list<array{slice_kind:string,dim1:?string,dim2:?string,dim3:?string,count:int|string,hospitals:?string}> $rows */
        $rows = $this->connection->fetchAllAssociative($sql, $params);

        return $this->parseRows($rows, $timeSeriesGrain, $withHospitals);
    }

    /**
     * @param list<array{slice_kind:string,dim1:?string,dim2:?string,dim3:?string,count:int|string,hospitals:?string}> $rows
     */
    private function parseRows(array $rows, TimeSeriesGrain $grain, bool $withHospitals): OverviewSliceData
    {
        $hospitalsByCell = [];
        $monthlyRows = [];
        $transportTimeBucketCounts = [];
        $transportTypeBucketCounts = [];
        $dayTimeHeatmapCells = [];
        $shiftHeatmapCells = [];

        foreach ($rows as $row) {
            $count = (int) $row['count'];
            $kind = $row['slice_kind'];
            $dim1 = $row['dim1'] ?? '';
            $dim2 = $row['dim2'] ?? '';
            $dim3 = $row['dim3'] ?? '';

            $cellKey = match ($kind) {
                'time_series' => 'time_series.'.TimeSeriesAxisFiller::isoKeyFromRow($this->timeSeriesRow($dim1, $dim2, $dim3, $count), $grain),
                'transport_time' => 'transport_time.'.$dim1,
                'transport_type' => 'transport_type.'.$dim1,
                'day_time_heatmap' => 'day_time.'.$dim1.'.'.$dim2,
                'shift_heatmap' => 'shift.'.$dim1.'.'.$dim2,
                default => null,
            };
            if (null !== $cellKey && $withHospitals) {
                $hospitalsByCell[$cellKey] = HospitalIdList::parse($row['hospitals'] ?? null);
            }

            match ($kind) {
                'time_series' => $monthlyRows[] = $this->timeSeriesRow($dim1, $dim2, $dim3, $count),
                'transport_time' => $transportTimeBucketCounts[$dim1] = $count,
                'transport_type' => $transportTypeBucketCounts[$dim1] = $count,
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

        return new OverviewSliceData(
            $monthlyRows,
            [],
            $transportTimeBucketCounts,
            $transportTypeBucketCounts,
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
