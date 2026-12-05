<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\GenericAnalysis\Registry;

use App\Statistics\Application\Cohort\HospitalCohortKey;
use App\Statistics\GenericAnalysis\Domain\Enum\AnalysisDimensionType;
use App\Statistics\GenericAnalysis\Domain\Exception\UnknownAnalysisDimensionException;
use App\Statistics\GenericAnalysis\Registry\DimensionRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DimensionRegistryTest extends TestCase
{
    private DimensionRegistry $registry;

    protected function setUp(): void
    {
        $this->registry = new DimensionRegistry();
    }

    public function testResolvesTemporalMonthWithFixedBuckets(): void
    {
        $month = $this->registry->get('month');

        self::assertSame('created_month', $month->column);
        self::assertSame(AnalysisDimensionType::Temporal, $month->type);
        self::assertSame(range(1, 12), $month->fixedBuckets);
    }

    public function testAgeGroupUsesSqlExpressionNotRawUserColumn(): void
    {
        $ageGroup = $this->registry->get('age_group');

        self::assertNotNull($ageGroup->sqlExpression);
        self::assertStringContainsString('CASE', $ageGroup->sqlExpression);
        self::assertStringNotContainsString('100p', $ageGroup->sqlExpression);
        self::assertSame('age', $ageGroup->column);
        self::assertNotContains('100p', $ageGroup->fixedBuckets);
        self::assertArrayNotHasKey('100p', $ageGroup->valueLabels);
    }

    public function testHospitalCohortUsesCaseExpression(): void
    {
        $cohort = $this->registry->get('hospital_cohort');

        self::assertNotNull($cohort->sqlExpression);
        self::assertStringContainsString('urban_basic', $cohort->sqlExpression);
        self::assertStringContainsString('mixed_extended', $cohort->sqlExpression);
        self::assertStringContainsString('rural_full', $cohort->sqlExpression);
        self::assertCount(9, $cohort->fixedBuckets);
        self::assertSame(HospitalCohortKey::all()[0]->value(), $cohort->fixedBuckets[0]);
    }

    public function testResolvesSpecialityAndOccasionDimensions(): void
    {
        $speciality = $this->registry->get('speciality');
        $occasion = $this->registry->get('occasion');

        self::assertSame('speciality_id', $speciality->column);
        self::assertSame(AnalysisDimensionType::Categorical, $speciality->type);
        self::assertSame('occasion_id', $occasion->column);
        self::assertSame(AnalysisDimensionType::Categorical, $occasion->type);
    }

    public function testRegistersClinicalResourcesDimension(): void
    {
        $resources = $this->registry->get('clinical_resources');

        self::assertSame(['resus', 'cathlab'], $resources->fixedBuckets);
        self::assertSame('i.indicator_key', $resources->sqlExpression);
    }

    public function testRegistersClinicalFeaturesDimension(): void
    {
        $features = $this->registry->get('clinical_features');

        self::assertSame(
            ['with_physician', 'cpr', 'ventilation', 'shock', 'pregnancy', 'work_accident', 'infection'],
            $features->fixedBuckets,
        );
        self::assertArrayHasKey('cpr', $features->valueLabelTranslationKeys);
    }

    public function testUnknownDimensionThrows(): void
    {
        $this->expectException(UnknownAnalysisDimensionException::class);

        $this->registry->get('evil_column');
    }

    /**
     * @return iterable<string, array{string, string, list<int>}>
     */
    public static function projectionCodeDimensions(): iterable
    {
        yield 'transport type' => ['transport_type', 'transport_type_code', [1, 2]];
        yield 'day time bucket' => ['day_time_bucket', 'day_time_bucket_code', [2, 3, 4, 1]];
        yield 'shift bucket' => ['shift_bucket', 'shift_bucket_code', [2, 3, 1]];
    }

    /**
     * @param list<int> $expectedBuckets
     */
    #[DataProvider('projectionCodeDimensions')]
    public function testRegistersProjectionCodeDimensions(string $key, string $expectedColumn, array $expectedBuckets): void
    {
        $dimension = $this->registry->get($key);

        self::assertSame($expectedColumn, $dimension->column);
        self::assertSame($expectedBuckets, $dimension->fixedBuckets);
    }

    public function testRegistersSecondaryIndication(): void
    {
        $secondary = $this->registry->get('secondary_indication');

        self::assertSame('secondary_indication_normalized_id', $secondary->column);
    }

    public function testRegistersWithPhysicianAsBooleanDimension(): void
    {
        $withPhysician = $this->registry->get('with_physician');

        self::assertSame('is_with_physician', $withPhysician->column);
        self::assertSame(AnalysisDimensionType::Boolean, $withPhysician->type);
    }
}
