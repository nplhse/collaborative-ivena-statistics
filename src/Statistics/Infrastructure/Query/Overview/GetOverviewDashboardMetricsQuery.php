<?php

declare(strict_types=1);

namespace App\Statistics\Infrastructure\Query\Overview;

use App\Statistics\Application\DTO\StatisticsDrawerFilter;
use App\Statistics\Application\DTO\StatisticsPeriodBounds;
use App\Statistics\Application\Mapping\AllocationStatsDayTimeBucketProjectionCode;
use App\Statistics\Application\Mapping\AllocationStatsGenderProjectionCode;
use App\Statistics\Application\Mapping\AllocationStatsUrgencyProjectionCode;
use App\Statistics\Application\Mapping\StatisticsAgeGroupBucketSql;
use App\Statistics\Application\Mapping\StatisticsTransportTimeSql;
use App\Statistics\Infrastructure\Query\Overview\Dto\OverviewDashboardMetricsResult;
use App\Statistics\Infrastructure\Query\Privacy\HospitalBreakdown;
use App\Statistics\Infrastructure\Query\ProjectionFeatureQuery;
use App\Statistics\Infrastructure\Query\ProjectionResultCache;
use Doctrine\DBAL\Connection;

/**
 * Counts of the overview page. They are read per hospital and added up here, so the hospitals behind each count are
 * known for the small-cell rule (#1858) at no extra scan; the mean transport time of the monthly report needs its own scan.
 */
final readonly class GetOverviewDashboardMetricsQuery
{
    public function __construct(
        private Connection $connection,
        private ProjectionFeatureQuery $projectionFeatureQuery,
        private ProjectionResultCache $cache,
    ) {
    }

    /**
     * Cached until the projection changes (#1196); the period is keyed by its first and last projection row.
     */
    public function __invoke(OverviewQueryCriteria $criteria): OverviewDashboardMetricsResult
    {
        if ($criteria->hasEmptyHospitalScope()) {
            return OverviewDashboardMetricsResult::empty();
        }

        return $this->cache->get(
            // v2: the result no longer holds a median age (#2961).
            'overview_dashboard_metrics.v2',
            $this->compute(...),
            [
                new StatisticsPeriodBounds($criteria->from, $criteria->toExclusive),
                $criteria->hospitalIds,
                $criteria->dispatchAreaId,
                $criteria->drawerFilter,
            ],
        );
    }

    /**
     * @param list<int>|null $hospitalIds
     */
    private function compute(StatisticsPeriodBounds $period, ?array $hospitalIds, ?int $dispatchAreaId, ?StatisticsDrawerFilter $drawerFilter): OverviewDashboardMetricsResult
    {
        $criteria = OverviewQueryCriteria::fromPeriodBounds($period, $hospitalIds, $dispatchAreaId, drawerFilter: $drawerFilter);
        [$where, $params] = OverviewProjectionSqlFilter::buildWhereClause($criteria);
        $fromWhere = 'FROM allocation_stats_projection WHERE '.$where;

        $casesByHospital = HospitalBreakdown::fetch(
            $this->connection,
            array_map(static fn (string $condition): string => sprintf('COUNT(*) FILTER (WHERE %s)', $condition), $this->cellConditions()),
            $fromWhere,
            $params,
        );
        $count = static fn (string $key): int => array_sum($casesByHospital[$key] ?? []);

        $fetched = $this->connection->fetchAssociative(
            sprintf(
                'SELECT %s AS mean_transport_minutes %s',
                StatisticsTransportTimeSql::meanPreciseMinutes().' FILTER (WHERE arrival_at IS NOT NULL AND created_at IS NOT NULL)',
                $fromWhere,
            ),
            $params,
        );
        /** @var array<string, int|string|float|null> $averages */
        $averages = false === $fetched ? [] : $fetched;

        $ageGroupCounts = [];
        foreach (StatisticsAgeGroupBucketSql::BUCKET_KEYS as $bucketKey) {
            $ageGroupCounts[$bucketKey] = $count('age_group.'.$bucketKey);
        }

        return new OverviewDashboardMetricsResult(
            $count('scoped_total'),
            $count('with_physician'),
            $count('cpr'),
            $count('ventilated'),
            $count('shock'),
            $count('pregnant'),
            $count('work_accident'),
            $count('infectious'),
            $count('cathlab'),
            $count('resus'),
            [
                'M' => $count('gender.M'),
                'F' => $count('gender.F'),
                'X' => $count('gender.X'),
            ],
            [
                AllocationStatsUrgencyProjectionCode::Emergency->value => $count('urgency.'.AllocationStatsUrgencyProjectionCode::Emergency->value),
                AllocationStatsUrgencyProjectionCode::Inpatient->value => $count('urgency.'.AllocationStatsUrgencyProjectionCode::Inpatient->value),
                AllocationStatsUrgencyProjectionCode::Outpatient->value => $count('urgency.'.AllocationStatsUrgencyProjectionCode::Outpatient->value),
            ],
            $count('night_daytime'),
            $count('weekend'),
            $this->toFloatOrNull($averages['mean_transport_minutes'] ?? null),
            $ageGroupCounts,
            HospitalBreakdown::hospitalIds($casesByHospital),
            $count('age_valid'),
            $count('transport_valid'),
        );
    }

    /**
     * Cell key => condition: "scoped_total", the keys of {@see OverviewDashboardMetricsResult::clinicalCounts()} and
     * {@see OverviewDashboardMetricsResult::resourceCounts()}, "night_daytime", "weekend", "gender.M|F|X",
     * "urgency.1|2|3" and "age_group.<bucket>".
     *
     * @return array<string, string>
     */
    private function cellConditions(): array
    {
        $hasExtended = $this->projectionFeatureQuery->hasExtendedClinicalFeatureColumns();
        $conditions = [
            'scoped_total' => 'true',
            'with_physician' => 'is_with_physician = true',
            'cpr' => 'is_cpr = true',
            'ventilated' => 'is_ventilated = true',
            'shock' => $hasExtended ? 'is_shock = true' : 'false',
            'pregnant' => $hasExtended ? 'is_pregnant = true' : 'false',
            'work_accident' => $hasExtended ? 'is_work_accident = true' : 'false',
            'infectious' => 'infection_id IS NOT NULL',
            'cathlab' => 'requires_cathlab = true',
            'resus' => 'requires_resus = true',
            'night_daytime' => sprintf('day_time_bucket_code = %d', AllocationStatsDayTimeBucketProjectionCode::Night->value),
            'weekend' => 'created_weekday IN (6, 7)',
            // The values the median age and the mean transport time rest on (#2869).
            'age_valid' => 'age IS NOT NULL',
            'transport_valid' => StatisticsTransportTimeSql::validCondition(),
        ];
        foreach (AllocationStatsGenderProjectionCode::cases() as $code) {
            $letter = match ($code) {
                AllocationStatsGenderProjectionCode::Male => 'M',
                AllocationStatsGenderProjectionCode::Female => 'F',
                AllocationStatsGenderProjectionCode::Other => 'X',
            };
            $conditions['gender.'.$letter] = sprintf('gender_code = %d', $code->value);
        }
        foreach (AllocationStatsUrgencyProjectionCode::cases() as $code) {
            $conditions['urgency.'.$code->value] = sprintf('urgency_code = %d', $code->value);
        }
        foreach (StatisticsAgeGroupBucketSql::BUCKET_KEYS as $bucketKey) {
            $conditions['age_group.'.$bucketKey] = sprintf('(%s) = %s', StatisticsAgeGroupBucketSql::CASE_EXPRESSION, $this->connection->quote($bucketKey));
        }

        return $conditions;
    }

    private function toFloatOrNull(mixed $value): ?float
    {
        if (null === $value || '' === $value) {
            return null;
        }

        return (float) $value;
    }
}
