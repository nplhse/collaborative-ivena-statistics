<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\GenericAnalysis\Infrastructure\Query;

use App\Statistics\Application\DTO\StatisticsPeriodBounds;
use App\Statistics\Application\DTO\StatisticsScopeCriteria;
use App\Statistics\GenericAnalysis\Domain\DTO\AnalysisFilter;
use App\Statistics\GenericAnalysis\Domain\DTO\AnalysisQuery;
use App\Statistics\GenericAnalysis\Domain\Enum\AnalysisFilterOperator;
use App\Statistics\GenericAnalysis\Domain\Exception\UnknownAnalysisDimensionException;
use App\Statistics\GenericAnalysis\Infrastructure\Query\AllocationPopulationSqlBuilder;
use App\Statistics\GenericAnalysis\Infrastructure\Query\GenericAnalysisScopeSqlFilter;
use App\Statistics\GenericAnalysis\Registry\DimensionRegistry;
use Doctrine\DBAL\ArrayParameterType;
use PHPUnit\Framework\TestCase;

final class AllocationPopulationSqlBuilderTest extends TestCase
{
    private AllocationPopulationSqlBuilder $builder;

    protected function setUp(): void
    {
        $this->builder = new AllocationPopulationSqlBuilder(new DimensionRegistry(), new GenericAnalysisScopeSqlFilter());
    }

    public function testReadsTheProjectionUnderItsAliasAndQualifiesTheScope(): void
    {
        $population = $this->builder->build($this->query('urgency', scope: new StatisticsScopeCriteria(hospitalIds: [3], dispatchAreaId: 7)));

        self::assertSame('allocation_stats_projection a', $population->from);
        self::assertContains('a.hospital_id IN (:scope_hospital_ids)', $population->conditions);
        self::assertContains('a.dispatch_area_id = :scope_dispatch_area_id', $population->conditions);
        self::assertContains('a.urgency_code IS NOT NULL', $population->conditions);
        self::assertSame('a.urgency_code', $population->bucketExpression());
    }

    public function testAddsTheIndicatorUnpivotToTheFromClause(): void
    {
        $population = $this->builder->build($this->query('gender', series: 'clinical_resources'));

        self::assertTrue($population->usesUnpivot());
        self::assertSame("allocation_stats_projection a\nCROSS JOIN (VALUES ('resus'), ('cathlab')) AS i(indicator_key)", $population->from);
        self::assertSame('a.gender_code', $population->bucketExpression());
        self::assertSame('i.indicator_key', $population->seriesExpression());
        self::assertStringContainsString('a.requires_resus IS TRUE', $population->indicatorMatchCondition());
    }

    public function testTwoIndicatorAxesUnpivotTwiceAndMatchBoth(): void
    {
        $population = $this->builder->build($this->query('clinical_resources', series: 'clinical_features'));

        self::assertStringContainsString('AS i(indicator_key)', $population->from);
        self::assertStringContainsString('AS j(indicator_key)', $population->from);
        self::assertSame('i.indicator_key', $population->bucketExpression());
        self::assertSame('j.indicator_key', $population->seriesExpression());
        self::assertStringStartsWith('(CASE i.indicator_key', $population->indicatorMatchCondition());
        self::assertStringContainsString(') AND (CASE j.indicator_key', $population->indicatorMatchCondition());
    }

    public function testAnUnknownAgeGroupFilterSetsNoRestriction(): void
    {
        $population = $this->builder->build($this->query('urgency', filters: [
            new AnalysisFilter('age_group', AnalysisFilterOperator::Equals, 'not_an_age_group'),
        ]));

        self::assertContains('TRUE', $population->conditions);
        self::assertArrayNotHasKey('filter_age_group', $population->params);
    }

    public function testAFilterOnAnUnknownDimensionIsRejected(): void
    {
        $this->expectException(UnknownAnalysisDimensionException::class);

        $this->builder->build($this->query('urgency', filters: [
            new AnalysisFilter('no_such_dimension', AnalysisFilterOperator::Equals, 1),
        ]));
    }

    public function testInFilterBindsIntegerCodesAsIntegers(): void
    {
        $population = $this->builder->build($this->query('urgency', filters: [
            new AnalysisFilter('indication', AnalysisFilterOperator::In, [101, 102]),
        ]));

        self::assertContains('a.indication_normalized_id IN (:filter_indication)', $population->conditions);
        self::assertSame([101, 102], $population->params['filter_indication']);
        self::assertSame(ArrayParameterType::INTEGER, $population->types['filter_indication']);
    }

    public function testInFilterBindsBucketKeysAsStrings(): void
    {
        $population = $this->builder->build($this->query('urgency', filters: [
            new AnalysisFilter('transport_time_bucket', AnalysisFilterOperator::In, ['under_10', '10_20']),
        ]));

        self::assertSame(['under_10', '10_20'], $population->params['filter_transport_time_bucket']);
        self::assertSame(ArrayParameterType::STRING, $population->types['filter_transport_time_bucket']);
    }

    /**
     * @param list<AnalysisFilter> $filters
     */
    private function query(string $primary, ?string $series = null, ?StatisticsScopeCriteria $scope = null, array $filters = []): AnalysisQuery
    {
        return new AnalysisQuery(
            primaryDimensionKey: $primary,
            scopeCriteria: $scope ?? StatisticsScopeCriteria::public(),
            periodBounds: new StatisticsPeriodBounds(null),
            seriesDimensionKey: $series,
            filters: $filters,
        );
    }
}
