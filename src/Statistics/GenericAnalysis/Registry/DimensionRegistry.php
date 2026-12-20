<?php

declare(strict_types=1);

namespace App\Statistics\GenericAnalysis\Registry;

use App\Allocation\Domain\Enum\HospitalLocation;
use App\Allocation\Domain\Enum\HospitalSize;
use App\Allocation\Domain\Enum\HospitalTier;
use App\Statistics\Application\Cohort\HospitalCohortKey;
use App\Statistics\Application\Mapping\AllocationStatsDayTimeBucketProjectionCode;
use App\Statistics\Application\Mapping\AllocationStatsGenderProjectionCode;
use App\Statistics\Application\Mapping\AllocationStatsShiftBucketProjectionCode;
use App\Statistics\Application\Mapping\AllocationStatsTransportTypeProjectionCode;
use App\Statistics\Application\Mapping\AllocationStatsUrgencyProjectionCode;
use App\Statistics\Application\Mapping\ClinicalIndicatorDefinition;
use App\Statistics\Application\Mapping\ClinicalIndicatorDefinitions;
use App\Statistics\Application\Mapping\StatisticsAgeGroupBucketSql;
use App\Statistics\Application\Mapping\StatisticsTransportTimeBucketSql;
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

    public function __construct()
    {
        $this->registerDefaults();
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
        $this->register($this->temporalDimension('year', 'created_year', 'Year', range(2000, 2100), 'line'));
        $this->register($this->temporalDimension('quarter', 'created_quarter', 'Quarter', [1, 2, 3, 4]));
        $this->register($this->temporalDimension('month', 'created_month', 'Month', range(1, 12)));
        $this->register($this->temporalDimension('week', 'created_week', 'Calendar week', range(1, 53)));
        $this->register(new AnalysisDimension(
            key: 'day',
            column: 'created_day',
            label: 'Day',
            type: AnalysisDimensionType::Temporal,
            recommendedChartType: 'line',
            sqlExpression: "to_char(make_date(created_year, created_month, created_day), 'YYYY-MM-DD')",
        ));
        $this->register(new AnalysisDimension(
            key: AnalysisDimension::ALLOCATION_TOTAL_KEY,
            column: '',
            label: 'All allocations',
            type: AnalysisDimensionType::Categorical,
            recommendedChartType: 'bar',
            sqlExpression: "'all'",
            fixedBuckets: ['all'],
            valueLabelTranslationKeys: [
                'all' => 'stats.analysis_explorer.grain.all_allocations',
            ],
        ));
        $this->register($this->clinicalIndicatorDimension(
            ClinicalIndicatorDefinitions::DIMENSION_RESOURCES,
            'Clinical resources',
            ClinicalIndicatorDefinitions::forDimension(ClinicalIndicatorDefinitions::DIMENSION_RESOURCES),
        ));
        $this->register($this->clinicalIndicatorDimension(
            ClinicalIndicatorDefinitions::DIMENSION_FEATURES,
            'Clinical features',
            ClinicalIndicatorDefinitions::forDimension(ClinicalIndicatorDefinitions::DIMENSION_FEATURES),
        ));
        $this->register(new AnalysisDimension(
            key: 'weekday',
            column: 'created_weekday',
            label: 'Weekday',
            type: AnalysisDimensionType::Temporal,
            recommendedChartType: 'bar',
            fixedBuckets: [1, 2, 3, 4, 5, 6, 7],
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
        $this->register($this->temporalDimension('hour', 'created_hour', 'Hour', range(0, 23)));

        $this->register(new AnalysisDimension(
            key: 'gender',
            column: 'gender_code',
            label: 'Gender',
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
            column: 'age',
            label: 'Age (years)',
            type: AnalysisDimensionType::Numeric,
            recommendedChartType: 'histogram',
        ));

        $this->register(new AnalysisDimension(
            key: 'age_group',
            column: 'age',
            label: 'Age group',
            type: AnalysisDimensionType::Categorical,
            recommendedChartType: 'bar',
            // Same buckets as Benchmarking, Insights and Overview: adults from 18 (#181).
            sqlExpression: StatisticsAgeGroupBucketSql::CASE_EXPRESSION,
            fixedBuckets: [...StatisticsAgeGroupBucketSql::DISPLAY_BUCKET_KEYS, 'unknown'],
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
            requiresNonNullSourceColumn: 'age',
        ));

        $this->register(new AnalysisDimension(
            key: 'urgency',
            column: 'urgency_code',
            label: 'Urgency',
            type: AnalysisDimensionType::Categorical,
            valueLabelTranslationKeys: [
                AllocationStatsUrgencyProjectionCode::Emergency->value => AllocationStatsUrgencyProjectionCode::Emergency->labelTranslationKey(),
                AllocationStatsUrgencyProjectionCode::Inpatient->value => AllocationStatsUrgencyProjectionCode::Inpatient->labelTranslationKey(),
                AllocationStatsUrgencyProjectionCode::Outpatient->value => AllocationStatsUrgencyProjectionCode::Outpatient->labelTranslationKey(),
            ],
        ));

        $categorical = static fn (string $key, string $column, string $label): AnalysisDimension => new AnalysisDimension(
            key: $key,
            column: $column,
            label: $label,
            type: AnalysisDimensionType::Categorical,
        );

        $this->register($this->hospitalCohortDimension());

        $this->register($categorical('department', 'department_id', 'Department'));
        $this->register($categorical('speciality', 'speciality_id', 'Speciality'));
        $this->register($categorical('occasion', 'occasion_id', 'Occasion'));
        $this->register($categorical('assignment', 'assignment_id', 'Assignment type'));
        $this->register($categorical('indication', 'indication_normalized_id', 'Indication'));
        $this->register($categorical('secondary_indication', 'secondary_indication_normalized_id', 'Secondary indication'));
        $this->register($categorical('infection', 'infection_id', 'Infection'));
        $this->register($categorical('hospital', 'hospital_id', 'Hospital'));
        // Synthetic series of the reference comparison (#1346); only set by ReferenceComparisonModifier, never chosen
        // as an axis. Buckets: the reference hospital ids and the pooled rest.
        $this->register(new AnalysisDimension(
            key: ReferenceComparison::DIMENSION_KEY,
            column: 'hospital_id',
            label: 'Reference comparison',
            type: AnalysisDimensionType::Categorical,
            sqlExpression: sprintf(
                "CASE WHEN hospital_id IN (:%s) THEN hospital_id::text ELSE '%s' END",
                ReferenceComparison::PARAMETER,
                ReferenceComparison::OTHERS_BUCKET,
            ),
            valueLabelTranslationKeys: [
                ReferenceComparison::OTHERS_BUCKET => 'stats.analysis_explorer.reference_comparison.others',
            ],
        ));
        $this->register($categorical('dispatchArea', 'dispatch_area_id', 'Dispatch area'));
        $this->register($categorical('state', 'state_id', 'State'));

        $this->register($this->transportTypeDimension());
        $this->register($this->dayTimeBucketDimension());
        $this->register($this->shiftBucketDimension());
        $this->register($this->transportTimeBucketDimension());

        $boolean = static fn (string $key, string $column, string $label): AnalysisDimension => new AnalysisDimension(
            key: $key,
            column: $column,
            label: $label,
            type: AnalysisDimensionType::Boolean,
            fixedBuckets: [1, 0],
        );

        $this->register($boolean('resus', 'requires_resus', 'Resuscitation required'));
        $this->register($boolean('cathlab', 'requires_cathlab', 'Cath lab required'));
        $this->register($boolean('cpr', 'is_cpr', 'CPR'));
        $this->register($boolean('ventilation', 'is_ventilated', 'Ventilation'));
        $this->register($boolean('shock', 'is_shock', 'Shock'));
        $this->register($boolean('workAccident', 'is_work_accident', 'Work accident'));
        $this->register($boolean('pregnancy', 'is_pregnant', 'Pregnancy'));
        $this->register($boolean('with_physician', 'is_with_physician', 'Physician accompaniment'));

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
            label: 'Hospital tier',
            type: AnalysisDimensionType::Categorical,
            sqlExpression: 'h.tier',
            valueLabelTranslationKeys: $enumTranslationKeys('hospital.tier.', HospitalTier::cases()),
            dataSource: $source,
        ));

        $this->register(new AnalysisDimension(
            key: 'hospital_size',
            column: 'size',
            label: 'Hospital size',
            type: AnalysisDimensionType::Categorical,
            sqlExpression: 'h.size',
            valueLabelTranslationKeys: $enumTranslationKeys('hospital.size.', HospitalSize::cases()),
            dataSource: $source,
        ));

        $this->register(new AnalysisDimension(
            key: 'hospital_location',
            column: 'location',
            label: 'Hospital location',
            type: AnalysisDimensionType::Categorical,
            sqlExpression: 'h.location',
            valueLabelTranslationKeys: $enumTranslationKeys('hospital.location.', HospitalLocation::cases()),
            dataSource: $source,
        ));

        $this->register(new AnalysisDimension(
            key: 'hospital_state',
            column: 'state_id',
            label: 'State',
            type: AnalysisDimensionType::Categorical,
            sqlExpression: 's.id',
            dataSource: $source,
        ));

        $this->register(new AnalysisDimension(
            key: 'hospital_dispatch_area',
            column: 'dispatch_area_id',
            label: 'Dispatch area',
            type: AnalysisDimensionType::Categorical,
            sqlExpression: 'da.id',
            dataSource: $source,
        ));

        $this->register(new AnalysisDimension(
            key: 'hospital_entity',
            column: 'id',
            label: 'Hospital',
            type: AnalysisDimensionType::Categorical,
            sqlExpression: 'h.id',
            dataSource: $source,
        ));

        $this->register($this->hospitalMasterCohortDimension());

        $this->register(new AnalysisDimension(
            key: HospitalAnalysisConstants::POPULATION_GROUP_DIMENSION_KEY,
            column: 'population_group',
            label: 'Participation group',
            type: AnalysisDimensionType::Categorical,
            sqlExpression: sprintf(
                "CASE WHEN h.is_participating THEN '%s' ELSE '%s' END",
                HospitalAnalysisConstants::POPULATION_GROUP_PARTICIPATING,
                HospitalAnalysisConstants::POPULATION_GROUP_NON_PARTICIPATING,
            ),
            fixedBuckets: [
                HospitalAnalysisConstants::POPULATION_GROUP_PARTICIPATING,
                HospitalAnalysisConstants::POPULATION_GROUP_NON_PARTICIPATING,
            ],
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

        $cohortBuckets = [];
        foreach (HospitalCohortKey::all() as $cohortKey) {
            $cohortBuckets[] = $cohortKey->value();
        }

        return new AnalysisDimension(
            key: 'hospital_master_cohort',
            column: 'location',
            label: 'Hospital cohort',
            type: AnalysisDimensionType::Categorical,
            recommendedChartType: 'bar',
            sqlExpression: $cohortSql,
            fixedBuckets: $cohortBuckets,
            requiresNonNullSourceColumn: 'h.tier',
            dataSource: AnalysisDataSource::Hospitals,
        );
    }

    private function transportTypeDimension(): AnalysisDimension
    {
        $translationKeys = [];
        $fixedBuckets = [];
        foreach (AllocationStatsTransportTypeProjectionCode::displayOrder() as $case) {
            $fixedBuckets[] = $case->value;
            $translationKeys[$case->value] = match ($case) {
                AllocationStatsTransportTypeProjectionCode::Ground => 'stats.indication.transport.ground',
                AllocationStatsTransportTypeProjectionCode::Air => 'stats.indication.transport.air',
            };
        }

        return new AnalysisDimension(
            key: 'transport_type',
            column: 'transport_type_code',
            label: 'Transport type',
            type: AnalysisDimensionType::Categorical,
            recommendedChartType: 'bar',
            fixedBuckets: $fixedBuckets,
            valueLabelTranslationKeys: $translationKeys,
        );
    }

    private function dayTimeBucketDimension(): AnalysisDimension
    {
        $translationKeys = [];
        $fixedBuckets = [];
        foreach (AllocationStatsDayTimeBucketProjectionCode::displayOrder() as $case) {
            $fixedBuckets[] = $case->value;
            $translationKeys[$case->value] = $case->labelTranslationKey();
        }

        return new AnalysisDimension(
            key: 'day_time_bucket',
            column: 'day_time_bucket_code',
            label: 'Day-time bucket',
            type: AnalysisDimensionType::Categorical,
            recommendedChartType: 'bar',
            fixedBuckets: $fixedBuckets,
            valueLabelTranslationKeys: $translationKeys,
        );
    }

    private function shiftBucketDimension(): AnalysisDimension
    {
        $translationKeys = [];
        $fixedBuckets = [];
        foreach (AllocationStatsShiftBucketProjectionCode::displayOrder() as $case) {
            $fixedBuckets[] = $case->value;
            $translationKeys[$case->value] = $case->labelTranslationKey();
        }

        return new AnalysisDimension(
            key: 'shift_bucket',
            column: 'shift_bucket_code',
            label: 'Shift bucket',
            type: AnalysisDimensionType::Categorical,
            recommendedChartType: 'bar',
            fixedBuckets: $fixedBuckets,
            valueLabelTranslationKeys: $translationKeys,
        );
    }

    /**
     * @param list<ClinicalIndicatorDefinition> $definitions
     */
    private function clinicalIndicatorDimension(
        string $key,
        string $label,
        array $definitions,
    ): AnalysisDimension {
        $fixedBuckets = [];
        $translationKeys = [];
        foreach ($definitions as $definition) {
            $fixedBuckets[] = $definition->bucketKey;
            $translationKeys[$definition->bucketKey] = $definition->labelTranslationKey;
        }

        return new AnalysisDimension(
            key: $key,
            column: 'indicator_key',
            label: $label,
            type: AnalysisDimensionType::Categorical,
            recommendedChartType: 'bar',
            sqlExpression: 'i.indicator_key',
            fixedBuckets: $fixedBuckets,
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
            column: 'transport_time_minutes',
            label: 'Transport time bucket',
            type: AnalysisDimensionType::Categorical,
            recommendedChartType: 'bar',
            sqlExpression: StatisticsTransportTimeBucketSql::CASE_EXPRESSION,
            fixedBuckets: StatisticsTransportTimeBucketSql::DISPLAY_BUCKET_KEYS,
            valueLabelTranslationKeys: $translationKeys,
            nullBucketKeys: ['unknown'],
        );
    }

    /**
     * @param list<int|string> $fixedBuckets
     */
    private function temporalDimension(
        string $key,
        string $column,
        string $label,
        array $fixedBuckets,
        string $chart = 'bar',
    ): AnalysisDimension {
        return new AnalysisDimension(
            key: $key,
            column: $column,
            label: $label,
            type: AnalysisDimensionType::Temporal,
            recommendedChartType: $chart,
            fixedBuckets: $fixedBuckets,
        );
    }

    private function hospitalCohortDimension(): AnalysisDimension
    {
        $branches = [];
        foreach (HospitalCohortKey::all() as $cohortKey) {
            $branches[] = sprintf(
                'WHEN hospital_location_code = %d AND hospital_tier_code = %d THEN \'%s\'',
                $cohortKey->locationProjectionCode()->value,
                $cohortKey->tierProjectionCode()->value,
                $cohortKey->value(),
            );
        }

        $cohortSql = 'CASE '.implode(' ', $branches).' ELSE NULL END';

        /** @var list<string> $cohortBuckets */
        $cohortBuckets = [];
        foreach (HospitalCohortKey::all() as $cohortKey) {
            $cohortBuckets[] = $cohortKey->value();
        }

        return new AnalysisDimension(
            key: 'hospital_cohort',
            column: 'hospital_location_code',
            label: 'Hospital cohort',
            type: AnalysisDimensionType::Categorical,
            recommendedChartType: 'bar',
            sqlExpression: $cohortSql,
            fixedBuckets: $cohortBuckets,
        );
    }
}
