<?php

declare(strict_types=1);

namespace App\Statistics\GenericAnalysis\Registry;

use App\Allocation\Domain\Enum\HospitalLocation;
use App\Allocation\Domain\Enum\HospitalSize;
use App\Allocation\Domain\Enum\HospitalTier;
use App\Statistics\Application\Cohort\HospitalCohortKey;
use App\Statistics\Application\FactSource\EncounterFactSourceRegistry;
use App\Statistics\Application\Mapping\AllocationStatsDayTimeBucketProjectionCode;
use App\Statistics\Application\Mapping\AllocationStatsGenderProjectionCode;
use App\Statistics\Application\Mapping\AllocationStatsShiftBucketProjectionCode;
use App\Statistics\Application\Mapping\AllocationStatsTransportTypeProjectionCode;
use App\Statistics\Application\Mapping\AllocationStatsUrgencyProjectionCode;
use App\Statistics\Application\Mapping\ClinicalIndicatorDefinition;
use App\Statistics\Application\Mapping\ClinicalIndicatorDefinitions;
use App\Statistics\Application\Mapping\StatisticsAgeGroupBucketSql;
use App\Statistics\Application\Mapping\StatisticsTransportTimeBucketSql;
use App\Statistics\GenericAnalysis\Domain\AllocationProjection;
use App\Statistics\GenericAnalysis\Domain\DTO\AnalysisDimension;
use App\Statistics\GenericAnalysis\Domain\Enum\AnalysisDataSource;
use App\Statistics\GenericAnalysis\Domain\Enum\AnalysisDimensionType;
use App\Statistics\GenericAnalysis\Domain\Exception\UnknownAnalysisDimensionException;
use App\Statistics\GenericAnalysis\Domain\HospitalAnalysisConstants;
use App\Statistics\GenericAnalysis\Domain\ReferenceComparison;

final class DimensionRegistry
{
    /** @var array<string, AnalysisDimension> */
    private array $dimensions = [];

    public function __construct(?EncounterFactSourceRegistry $factSources = null)
    {
        $this->registerDefaults();
        foreach (PluginDimensions::from($factSources?->all() ?? []) as $dimension) {
            $this->register($dimension);
        }
    }

    public function get(string $key): AnalysisDimension
    {
        return $this->dimensions[$key] ?? throw UnknownAnalysisDimensionException::forKey($key);
    }

    public function has(string $key): bool
    {
        return isset($this->dimensions[$key]);
    }

    /**
     * @return list<AnalysisDimension>
     */
    public function all(): array
    {
        return array_values($this->dimensions);
    }

    /**
     * @return list<AnalysisDimension>
     */
    public function forDataSource(AnalysisDataSource $dataSource): array
    {
        return array_values(array_filter(
            $this->dimensions,
            static fn (AnalysisDimension $dimension): bool => $dimension->dataSource === $dataSource,
        ));
    }

    private function register(AnalysisDimension $dimension): void
    {
        $this->dimensions[$dimension->key] = $dimension;
    }

    private function registerDefaults(): void
    {
        $this->register($this->temporalDimension('year', 'created_year', 'line'));
        $this->register($this->temporalDimension('quarter', 'created_quarter'));
        $this->register($this->temporalDimension('month', 'created_month'));
        $this->register($this->temporalDimension('week', 'created_week'));
        // Chronological units with their year (#2997): integers sort by time and are cheaper than formatted dates.
        $this->register($this->temporalDimension('calendar_quarter', 'created_quarter', 'line', 'a.created_year * 10 + a.created_quarter'));
        $this->register($this->temporalDimension('calendar_month', 'created_month', 'line', 'a.created_year * 100 + a.created_month'));
        // The projection stores the ISO week with the calendar year. The days around New Year can belong to a week of the other year.
        $this->register($this->temporalDimension('calendar_week', 'created_week', 'line', <<<'SQL'
            (CASE
                WHEN a.created_month = 1 AND a.created_week >= 52 THEN a.created_year - 1
                WHEN a.created_month = 12 AND a.created_week = 1 THEN a.created_year + 1
                ELSE a.created_year
            END) * 100 + a.created_week
            SQL));
        $this->register(new AnalysisDimension(
            key: 'day',
            column: AllocationProjection::column('created_day'),
            type: AnalysisDimensionType::Temporal,
            recommendedChartType: 'line',
            sqlExpression: "to_char(make_date(a.created_year, a.created_month, a.created_day), 'YYYY-MM-DD')",
        ));
        $this->register(new AnalysisDimension(
            key: AnalysisDimension::ALLOCATION_TOTAL_KEY,
            column: '',
            type: AnalysisDimensionType::Categorical,
            recommendedChartType: 'bar',
            sqlExpression: "'all'",
            valueLabelTranslationKeys: [
                'all' => 'stats.analysis_explorer.grain.all_allocations',
            ],
        ));
        $this->register($this->clinicalIndicatorDimension(
            ClinicalIndicatorDefinitions::DIMENSION_RESOURCES,
            ClinicalIndicatorDefinitions::forDimension(ClinicalIndicatorDefinitions::DIMENSION_RESOURCES),
        ));
        $this->register($this->clinicalIndicatorDimension(
            ClinicalIndicatorDefinitions::DIMENSION_FEATURES,
            ClinicalIndicatorDefinitions::forDimension(ClinicalIndicatorDefinitions::DIMENSION_FEATURES),
        ));
        $this->register(new AnalysisDimension(
            key: 'weekday',
            column: AllocationProjection::column('created_weekday'),
            type: AnalysisDimensionType::Temporal,
            recommendedChartType: 'bar',
            valueLabelTranslationKeys: [
                1 => 'stats.indication.weekday.1',
                2 => 'stats.indication.weekday.2',
                3 => 'stats.indication.weekday.3',
                4 => 'stats.indication.weekday.4',
                5 => 'stats.indication.weekday.5',
                6 => 'stats.indication.weekday.6',
                7 => 'stats.indication.weekday.7',
            ],
        ));
        $this->register($this->temporalDimension('hour', 'created_hour'));

        $this->register(new AnalysisDimension(
            key: 'gender',
            column: AllocationProjection::column('gender_code'),
            type: AnalysisDimensionType::Categorical,
            recommendedChartType: 'pie',
            valueLabelTranslationKeys: [
                AllocationStatsGenderProjectionCode::Male->value => AllocationStatsGenderProjectionCode::Male->labelTranslationKey(),
                AllocationStatsGenderProjectionCode::Female->value => AllocationStatsGenderProjectionCode::Female->labelTranslationKey(),
                AllocationStatsGenderProjectionCode::Other->value => AllocationStatsGenderProjectionCode::Other->labelTranslationKey(),
            ],
        ));

        $this->register(new AnalysisDimension(
            key: 'age',
            column: AllocationProjection::column('age'),
            type: AnalysisDimensionType::Numeric,
            recommendedChartType: 'histogram',
        ));

        $this->register(new AnalysisDimension(
            key: 'age_group',
            column: AllocationProjection::column('age'),
            type: AnalysisDimensionType::Categorical,
            recommendedChartType: 'bar',
            // Same buckets as Benchmarking, Insights and Overview: adults from 18 (#181).
            sqlExpression: StatisticsAgeGroupBucketSql::caseExpressionFor(AllocationProjection::column('age')),
            valueLabels: [
                '0_17' => '0–17',
                '18_29' => '18–29',
                '30_39' => '30–39',
                '40_49' => '40–49',
                '50_59' => '50–59',
                '60_69' => '60–69',
                '70_79' => '70–79',
                '80_89' => '80–89',
                '90_99' => '90–99',
            ],
            valueLabelTranslationKeys: [
                'unknown' => 'stats.benchmark.age_group.unknown',
            ],
            nullBucketKeys: ['unknown'],
            requiresNonNullSourceColumn: AllocationProjection::column('age'),
        ));

        $this->register(new AnalysisDimension(
            key: 'urgency',
            column: AllocationProjection::column('urgency_code'),
            type: AnalysisDimensionType::Categorical,
            valueLabelTranslationKeys: [
                AllocationStatsUrgencyProjectionCode::Emergency->value => AllocationStatsUrgencyProjectionCode::Emergency->labelTranslationKey(),
                AllocationStatsUrgencyProjectionCode::Inpatient->value => AllocationStatsUrgencyProjectionCode::Inpatient->labelTranslationKey(),
                AllocationStatsUrgencyProjectionCode::Outpatient->value => AllocationStatsUrgencyProjectionCode::Outpatient->labelTranslationKey(),
            ],
        ));

        $categorical = static fn (string $key, string $column): AnalysisDimension => new AnalysisDimension(
            key: $key,
            column: AllocationProjection::column($column),
            type: AnalysisDimensionType::Categorical,
        );

        $this->register($this->hospitalCohortDimension());

        $this->register($categorical('department', 'department_id'));
        $this->register($categorical('speciality', 'speciality_id'));
        $this->register($categorical('occasion', 'occasion_id'));
        $this->register($categorical('assignment', 'assignment_id'));
        $this->register($categorical('indication', 'indication_normalized_id'));
        $this->register($categorical('secondary_indication', 'secondary_indication_normalized_id'));
        $this->register($categorical('infection', 'infection_id'));
        $this->register($categorical('hospital', 'hospital_id'));
        // Synthetic series of the reference comparison (#1346); only set by ReferenceComparisonModifier, never chosen
        // as an axis. Buckets: the reference hospital ids and the pooled rest.
        $this->register(new AnalysisDimension(
            key: ReferenceComparison::DIMENSION_KEY,
            column: AllocationProjection::column('hospital_id'),
            type: AnalysisDimensionType::Categorical,
            sqlExpression: sprintf(
                "CASE WHEN a.hospital_id IN (:%s) THEN a.hospital_id::text ELSE '%s' END",
                ReferenceComparison::PARAMETER,
                ReferenceComparison::OTHERS_BUCKET,
            ),
            valueLabelTranslationKeys: [
                ReferenceComparison::OTHERS_BUCKET => 'stats.analysis_explorer.reference_comparison.others',
            ],
        ));
        $this->register($categorical('dispatchArea', 'dispatch_area_id'));
        $this->register($categorical('state', 'state_id'));

        $this->register($this->transportTypeDimension());
        $this->register($this->dayTimeBucketDimension());
        $this->register($this->shiftBucketDimension());
        $this->register($this->transportTimeBucketDimension());

        $boolean = static fn (string $key, string $column): AnalysisDimension => new AnalysisDimension(
            key: $key,
            column: AllocationProjection::column($column),
            type: AnalysisDimensionType::Boolean,
        );

        $this->register($boolean('resus', 'requires_resus'));
        $this->register($boolean('cathlab', 'requires_cathlab'));
        $this->register($boolean('cpr', 'is_cpr'));
        $this->register($boolean('ventilation', 'is_ventilated'));
        $this->register($boolean('shock', 'is_shock'));
        $this->register($boolean('workAccident', 'is_work_accident'));
        $this->register($boolean('pregnancy', 'is_pregnant'));
        $this->register($boolean('with_physician', 'is_with_physician'));

        $this->registerHospitalDimensions();
    }

    private function registerHospitalDimensions(): void
    {
        $source = AnalysisDataSource::Hospitals;

        $enumTranslationKeys = static fn (string $prefix, array $cases): array => array_combine(
            array_map(static fn (\BackedEnum $case): string => (string) $case->value, $cases),
            array_map(static fn (\BackedEnum $case): string => $prefix.(string) $case->value, $cases),
        );

        $this->register(new AnalysisDimension(
            key: 'hospital_tier',
            column: 'tier',
            type: AnalysisDimensionType::Categorical,
            sqlExpression: 'h.tier',
            valueLabelTranslationKeys: $enumTranslationKeys('hospital.tier.', HospitalTier::cases()),
            dataSource: $source,
            bucketOrder: array_column(HospitalTier::cases(), 'value'),
        ));

        $this->register(new AnalysisDimension(
            key: 'hospital_size',
            column: 'size',
            type: AnalysisDimensionType::Categorical,
            sqlExpression: 'h.size',
            valueLabelTranslationKeys: $enumTranslationKeys('hospital.size.', HospitalSize::cases()),
            dataSource: $source,
            bucketOrder: array_column(HospitalSize::cases(), 'value'),
        ));

        $this->register(new AnalysisDimension(
            key: 'hospital_location',
            column: 'location',
            type: AnalysisDimensionType::Categorical,
            sqlExpression: 'h.location',
            valueLabelTranslationKeys: $enumTranslationKeys('hospital.location.', HospitalLocation::cases()),
            dataSource: $source,
            bucketOrder: array_column(HospitalLocation::cases(), 'value'),
        ));

        $this->register(new AnalysisDimension(
            key: 'hospital_state',
            column: 'state_id',
            type: AnalysisDimensionType::Categorical,
            sqlExpression: 's.id',
            dataSource: $source,
        ));

        $this->register(new AnalysisDimension(
            key: 'hospital_dispatch_area',
            column: 'dispatch_area_id',
            type: AnalysisDimensionType::Categorical,
            sqlExpression: 'da.id',
            dataSource: $source,
        ));

        $this->register(new AnalysisDimension(
            key: 'hospital_entity',
            column: 'id',
            type: AnalysisDimensionType::Categorical,
            sqlExpression: 'h.id',
            dataSource: $source,
        ));

        $this->register($this->hospitalMasterCohortDimension());

        $this->register(new AnalysisDimension(
            key: HospitalAnalysisConstants::POPULATION_GROUP_DIMENSION_KEY,
            column: 'population_group',
            type: AnalysisDimensionType::Categorical,
            sqlExpression: sprintf(
                "CASE WHEN h.is_participating THEN '%s' ELSE '%s' END",
                HospitalAnalysisConstants::POPULATION_GROUP_PARTICIPATING,
                HospitalAnalysisConstants::POPULATION_GROUP_NON_PARTICIPATING,
            ),
            valueLabelTranslationKeys: [
                HospitalAnalysisConstants::POPULATION_GROUP_PARTICIPATING => 'stats.generic_analysis.hospital_population.participating',
                HospitalAnalysisConstants::POPULATION_GROUP_NON_PARTICIPATING => 'stats.generic_analysis.hospital_population.non_participating',
            ],
            dataSource: $source,
        ));
    }

    private function hospitalMasterCohortDimension(): AnalysisDimension
    {
        $branches = [];
        foreach (HospitalCohortKey::all() as $cohortKey) {
            $branches[] = sprintf(
                "WHEN h.location = '%s' AND h.tier = '%s' THEN '%s'",
                $cohortKey->location->value,
                $cohortKey->tier->value,
                $cohortKey->value(),
            );
        }

        $cohortSql = 'CASE '.implode(' ', $branches).' ELSE NULL END';

        return new AnalysisDimension(
            key: 'hospital_master_cohort',
            column: 'location',
            type: AnalysisDimensionType::Categorical,
            recommendedChartType: 'bar',
            sqlExpression: $cohortSql,
            requiresNonNullSourceColumn: 'h.tier',
            dataSource: AnalysisDataSource::Hospitals,
            bucketOrder: array_map(static fn (HospitalCohortKey $key): string => $key->value(), HospitalCohortKey::all()),
        );
    }

    private function transportTypeDimension(): AnalysisDimension
    {
        $translationKeys = [];
        foreach (AllocationStatsTransportTypeProjectionCode::displayOrder() as $case) {
            $translationKeys[$case->value] = match ($case) {
                AllocationStatsTransportTypeProjectionCode::Ground => 'stats.indication.transport.ground',
                AllocationStatsTransportTypeProjectionCode::Air => 'stats.indication.transport.air',
            };
        }

        return new AnalysisDimension(
            key: 'transport_type',
            column: AllocationProjection::column('transport_type_code'),
            type: AnalysisDimensionType::Categorical,
            recommendedChartType: 'bar',
            valueLabelTranslationKeys: $translationKeys,
        );
    }

    private function dayTimeBucketDimension(): AnalysisDimension
    {
        $translationKeys = [];
        foreach (AllocationStatsDayTimeBucketProjectionCode::displayOrder() as $case) {
            $translationKeys[$case->value] = $case->labelTranslationKey();
        }

        return new AnalysisDimension(
            key: 'day_time_bucket',
            column: AllocationProjection::column('day_time_bucket_code'),
            type: AnalysisDimensionType::Categorical,
            recommendedChartType: 'bar',
            valueLabelTranslationKeys: $translationKeys,
        );
    }

    private function shiftBucketDimension(): AnalysisDimension
    {
        $translationKeys = [];
        foreach (AllocationStatsShiftBucketProjectionCode::displayOrder() as $case) {
            $translationKeys[$case->value] = $case->labelTranslationKey();
        }

        return new AnalysisDimension(
            key: 'shift_bucket',
            column: AllocationProjection::column('shift_bucket_code'),
            type: AnalysisDimensionType::Categorical,
            recommendedChartType: 'bar',
            valueLabelTranslationKeys: $translationKeys,
        );
    }

    /**
     * @param list<ClinicalIndicatorDefinition> $definitions
     */
    private function clinicalIndicatorDimension(
        string $key,
        array $definitions,
    ): AnalysisDimension {
        $translationKeys = [];
        foreach ($definitions as $definition) {
            $translationKeys[$definition->bucketKey] = $definition->labelTranslationKey;
        }

        return new AnalysisDimension(
            key: $key,
            column: 'indicator_key',
            type: AnalysisDimensionType::Categorical,
            recommendedChartType: 'bar',
            sqlExpression: 'i.indicator_key',
            valueLabelTranslationKeys: $translationKeys,
        );
    }

    private function transportTimeBucketDimension(): AnalysisDimension
    {
        $translationKeys = [];
        foreach (StatisticsTransportTimeBucketSql::DISPLAY_BUCKET_KEYS as $bucketKey) {
            $translationKeys[$bucketKey] = 'statistics.distribution.transport_time_bucket.'.$bucketKey;
        }

        return new AnalysisDimension(
            key: 'transport_time_bucket',
            column: AllocationProjection::column('transport_time_minutes'),
            type: AnalysisDimensionType::Categorical,
            recommendedChartType: 'bar',
            sqlExpression: StatisticsTransportTimeBucketSql::caseExpressionFor(AllocationProjection::column('transport_time_minutes')),
            valueLabelTranslationKeys: $translationKeys,
            nullBucketKeys: ['unknown'],
        );
    }

    private function temporalDimension(
        string $key,
        string $column,
        string $chart = 'bar',
        ?string $sqlExpression = null,
    ): AnalysisDimension {
        return new AnalysisDimension(
            key: $key,
            column: AllocationProjection::column($column),
            type: AnalysisDimensionType::Temporal,
            recommendedChartType: $chart,
            sqlExpression: $sqlExpression,
        );
    }

    private function hospitalCohortDimension(): AnalysisDimension
    {
        $branches = [];
        foreach (HospitalCohortKey::all() as $cohortKey) {
            $branches[] = sprintf(
                'WHEN a.hospital_location_code = %d AND a.hospital_tier_code = %d THEN \'%s\'',
                $cohortKey->locationProjectionCode()->value,
                $cohortKey->tierProjectionCode()->value,
                $cohortKey->value(),
            );
        }

        $cohortSql = 'CASE '.implode(' ', $branches).' ELSE NULL END';

        return new AnalysisDimension(
            key: 'hospital_cohort',
            column: AllocationProjection::column('hospital_location_code'),
            type: AnalysisDimensionType::Categorical,
            recommendedChartType: 'bar',
            sqlExpression: $cohortSql,
            bucketOrder: array_map(static fn (HospitalCohortKey $key): string => $key->value(), HospitalCohortKey::all()),
        );
    }
}
