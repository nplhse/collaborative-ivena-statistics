<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\GenericAnalysis\Infrastructure\Query;

use App\Statistics\Application\DTO\StatisticsPeriodBounds;
use App\Statistics\Application\DTO\StatisticsScopeCriteria;
use App\Statistics\Application\FactSource\EncounterFactSourceRegistry;
use App\Statistics\Contract\FactSource\EncounterFactSource;
use App\Statistics\Contract\FactSource\EncounterFactSourceProviderInterface;
use App\Statistics\Contract\FactSource\FactBucket;
use App\Statistics\Contract\FactSource\FactDimension;
use App\Statistics\Contract\FactSource\FactMeasure;
use App\Statistics\GenericAnalysis\Domain\DTO\AnalysisFilter;
use App\Statistics\GenericAnalysis\Domain\DTO\AnalysisQuery;
use App\Statistics\GenericAnalysis\Domain\Enum\AnalysisFilterOperator;
use App\Statistics\GenericAnalysis\Domain\Exception\UnknownAnalysisDimensionException;
use App\Statistics\GenericAnalysis\Infrastructure\Query\AllocationPopulationSqlBuilder;
use App\Statistics\GenericAnalysis\Infrastructure\Query\GenericAnalysisScopeSqlFilter;
use App\Statistics\GenericAnalysis\Registry\DimensionRegistry;
use App\Statistics\GenericAnalysis\Registry\MeasureRegistry;
use Doctrine\DBAL\ArrayParameterType;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\TranslatableMessage;

final class AllocationPopulationSqlBuilderTest extends TestCase
{
    private AllocationPopulationSqlBuilder $builder;

    protected function setUp(): void
    {
        $this->builder = new AllocationPopulationSqlBuilder(new DimensionRegistry(), new GenericAnalysisScopeSqlFilter(), new MeasureRegistry());
    }

    public function testReadsTheProjectionUnderItsAliasAndQualifiesTheScope(): void
    {
        $population = $this->builder->build($this->query('urgency', scope: new StatisticsScopeCriteria(hospitalIds: [3], dispatchAreaId: 7)));

        self::assertSame('allocation_stats_projection a', $population->from);
        self::assertContains('a.hospital_id IN (:scope_hospital_ids)', $population->conditions());
        self::assertContains('a.dispatch_area_id = :scope_dispatch_area_id', $population->conditions());
        self::assertContains('a.urgency_code IS NOT NULL', $population->conditions());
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

        self::assertContains('TRUE', $population->conditions());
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

        self::assertContains('a.indication_normalized_id IN (:filter_indication)', $population->conditions());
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

    public function testAPluginAxisJoinsTheAssignedEncounterOfTheSameHospitalAndItsFactSource(): void
    {
        $population = $this->pluginBuilder()->build($this->query('stay.linkage'));

        self::assertSame(
            "allocation_stats_projection a\n"
            ."LEFT JOIN encounter enc ON enc.allocation_id = a.id AND enc.hospital_id = a.hospital_id\n"
            .'LEFT JOIN stay_facts fs1 ON fs1.encounter_id = enc.id',
            $population->from,
        );
        self::assertSame("CASE WHEN fs1.encounter_id IS NULL THEN 'not_linked' ELSE 'linked' END", $population->bucketExpression());
    }

    public function testAPluginFilterJoinsItsFactSourceOnce(): void
    {
        $population = $this->pluginBuilder()->build($this->query('stay.linkage', filters: [
            new AnalysisFilter('stay.class', AnalysisFilterOperator::In, ['short']),
        ]));

        self::assertSame(1, substr_count($population->from, 'LEFT JOIN stay_facts fs1'));
        self::assertSame(1, substr_count($population->from, 'LEFT JOIN encounter enc'));
        self::assertContains("CASE WHEN fs1.class IN ('short', 'long') THEN fs1.class END IN (:filter_stay_class)", $population->conditions());
    }

    public function testAMeasureJoinsItsFactSourceAndKeepsOnlyValidValues(): void
    {
        $population = $this->pluginBuilder()->build($this->query('urgency')->withMeasure('stay.minutes'));

        self::assertStringContainsString('LEFT JOIN stay_facts fs1 ON fs1.encounter_id = enc.id', $population->from);
        self::assertContains('fs1.minutes IS NOT NULL AND fs1.minutes >= 0', $population->conditions());
        self::assertSame('fs1.minutes', $population->measure?->column);
    }

    public function testCoreAxesJoinNoEncounter(): void
    {
        $population = $this->pluginBuilder()->build($this->query('urgency', series: 'month'));

        self::assertSame('allocation_stats_projection a', $population->from);
    }

    private function pluginBuilder(): AllocationPopulationSqlBuilder
    {
        $provider = new class implements EncounterFactSourceProviderInterface {
            #[\Override]
            public static function factSources(): array
            {
                return [new EncounterFactSource(
                    pluginKey: 'stay',
                    key: 'stay.stay',
                    table: 'stay_facts',
                    label: new TranslatableMessage('stay'),
                    dimensions: [new FactDimension('stay.class', 'class', new TranslatableMessage('class'), [
                        new FactBucket('short', new TranslatableMessage('short')),
                        new FactBucket('long', new TranslatableMessage('long')),
                    ])],
                    measures: [new FactMeasure('stay.minutes', 'minutes', new TranslatableMessage('minutes'))],
                    pluginRecord: true,
                )];
            }
        };
        $factSources = new EncounterFactSourceRegistry([$provider]);

        return new AllocationPopulationSqlBuilder(
            new DimensionRegistry($factSources),
            new GenericAnalysisScopeSqlFilter(),
            new MeasureRegistry($factSources),
        );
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
