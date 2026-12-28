<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\GenericAnalysis\Registry;

use App\Statistics\Application\Cohort\HospitalCohortKey;
use App\Statistics\GenericAnalysis\Domain\DTO\AnalysisDimension;
use App\Statistics\GenericAnalysis\Domain\Enum\AnalysisDataSource;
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

    public function testResolvesTemporalMonthOnTheAliasedProjection(): void
    {
        $month = $this->registry->get('month');

        self::assertSame('a.created_month', $month->selectExpression());
        self::assertSame(AnalysisDimensionType::Temporal, $month->type);
    }

    public function testAgeGroupUsesSqlExpressionNotRawUserColumn(): void
    {
        $ageGroup = $this->registry->get('age_group');

        self::assertNotNull($ageGroup->sqlExpression);
        self::assertStringContainsString('CASE', $ageGroup->sqlExpression);
        self::assertStringContainsString('WHEN a.age IS NULL', $ageGroup->sqlExpression);
        self::assertStringNotContainsString('100p', $ageGroup->sqlExpression);
        self::assertSame('a.age', $ageGroup->requiresNonNullSourceColumn);
        self::assertArrayNotHasKey('100p', $ageGroup->valueLabels);
    }

    public function testHospitalCohortUsesCaseExpression(): void
    {
        $cohort = $this->registry->get('hospital_cohort');

        self::assertNotNull($cohort->sqlExpression);
        self::assertStringContainsString(HospitalCohortKey::all()[0]->value(), $cohort->sqlExpression);
        self::assertStringContainsString('urban_basic', $cohort->sqlExpression);
        self::assertStringContainsString('mixed_extended', $cohort->sqlExpression);
        self::assertStringContainsString('rural_full', $cohort->sqlExpression);
        self::assertStringContainsString('a.hospital_location_code', $cohort->sqlExpression);
        self::assertStringContainsString('a.hospital_tier_code', $cohort->sqlExpression);
    }

    public function testResolvesSpecialityAndOccasionDimensions(): void
    {
        $speciality = $this->registry->get('speciality');
        $occasion = $this->registry->get('occasion');

        self::assertSame('a.speciality_id', $speciality->selectExpression());
        self::assertSame(AnalysisDimensionType::Categorical, $speciality->type);
        self::assertSame('a.occasion_id', $occasion->selectExpression());
        self::assertSame(AnalysisDimensionType::Categorical, $occasion->type);
    }

    public function testRegistersClinicalResourcesDimension(): void
    {
        $resources = $this->registry->get('clinical_resources');

        self::assertSame(['resus', 'cathlab'], array_keys($resources->valueLabelTranslationKeys));
        self::assertSame('i.indicator_key', $resources->sqlExpression);
    }

    public function testRegistersClinicalFeaturesDimension(): void
    {
        $features = $this->registry->get('clinical_features');

        self::assertSame(
            ['with_physician', 'cpr', 'ventilation', 'shock', 'pregnancy', 'work_accident', 'infection'],
            array_keys($features->valueLabelTranslationKeys),
        );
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
        yield 'transport type' => ['transport_type', 'a.transport_type_code', [1, 2]];
        yield 'day time bucket' => ['day_time_bucket', 'a.day_time_bucket_code', [2, 3, 4, 1]];
        yield 'shift bucket' => ['shift_bucket', 'a.shift_bucket_code', [2, 3, 1]];
    }

    /**
     * @param list<int> $expectedBuckets
     */
    #[DataProvider('projectionCodeDimensions')]
    public function testRegistersProjectionCodeDimensions(string $key, string $expectedExpression, array $expectedBuckets): void
    {
        $dimension = $this->registry->get($key);

        self::assertSame($expectedExpression, $dimension->selectExpression());
        self::assertSame($expectedBuckets, array_keys($dimension->valueLabelTranslationKeys));
    }

    public function testRegistersSecondaryIndication(): void
    {
        $secondary = $this->registry->get('secondary_indication');

        self::assertSame('a.secondary_indication_normalized_id', $secondary->selectExpression());
    }

    public function testRegistersWithPhysicianAsBooleanDimension(): void
    {
        $withPhysician = $this->registry->get('with_physician');

        self::assertSame('a.is_with_physician', $withPhysician->selectExpression());
        self::assertSame(AnalysisDimensionType::Boolean, $withPhysician->type);
    }

    /**
     * A query may join further tables only when no allocation dimension reads an unqualified column (#2845).
     */
    public function testEveryAllocationDimensionReadsTheProjectionThroughItsAlias(): void
    {
        $unqualified = [];
        foreach ($this->registry->forDataSource(AnalysisDataSource::Allocations) as $dimension) {
            if ($this->readsOnlyQualifiedColumns($dimension)) {
                continue;
            }
            $unqualified[] = $dimension->key;
        }

        self::assertSame([], $unqualified);
    }

    private function readsOnlyQualifiedColumns(AnalysisDimension $dimension): bool
    {
        $expression = $dimension->selectExpression();
        if ("'all'" === $expression || 'i.indicator_key' === $expression) {
            return true;
        }

        // Strip string literals, qualified names, parameters and keywords; what is left must not name a column.
        $rest = preg_replace(["/'[^']*'/", '/\b[a-z]\.[a-z_]+\b/', '/:[a-z_]+/', '/::[a-z]+/'], ' ', $expression) ?? '';
        $rest = preg_replace('/\b(CASE|WHEN|THEN|ELSE|END|AND|OR|IN|IS|NOT|NULL|text|to_char|make_date|\d+)\b/i', ' ', $rest) ?? '';

        return '' === trim(preg_replace('/[\s(),=<>:+*-]+/', '', $rest) ?? '');
    }
}
