<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\AnalysisExplorer\Application;

use App\Statistics\AnalysisExplorer\Application\AnalysisDimensionLabelResolver;
use App\Statistics\AnalysisExplorer\Application\ExplorerMetricProfileRegistry;
use App\Statistics\AnalysisExplorer\Application\HospitalsDistributionResultMapper;
use App\Statistics\AnalysisExplorer\Domain\AnalysisQuery;
use App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisAxisRef;
use App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisResultRow;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDataSourceKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDimensionKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisMetricKey;
use App\Statistics\Application\Cohort\HospitalCohortLabelResolver;
use App\Statistics\Application\DTO\StatisticsPeriodBounds;
use App\Statistics\Application\DTO\StatisticsScopeCriteria;
use App\Statistics\Application\FactSource\EncounterFactSourceRegistry;
use App\Statistics\Contract\FactSource\EncounterFactSource;
use App\Statistics\Contract\FactSource\EncounterFactSourceProviderInterface;
use App\Statistics\Contract\FactSource\FactBucket;
use App\Statistics\Contract\FactSource\FactDimension;
use App\Statistics\Contract\FactSource\FactMeasure;
use App\Statistics\GenericAnalysis\Application\Contract\GenericAnalysisEntityLabelResolverInterface;
use App\Statistics\GenericAnalysis\Domain\DTO\AnalysisQuery as GenericAnalysisQuery;
use App\Statistics\GenericAnalysis\Registry\DimensionRegistry;
use App\Statistics\HospitalPopulation\Application\DescriptiveStatisticsCalculator;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatorInterface;

final class HospitalsDistributionResultMapperTest extends TestCase
{
    public function testMapsRawHospitalValuesIntoBoxPlotRowsPerBucket(): void
    {
        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(static fn (string $id): string => $id);

        $entityLabelResolver = $this->createStub(GenericAnalysisEntityLabelResolverInterface::class);
        $entityLabelResolver->method('supports')->willReturn(false);

        $mapper = new HospitalsDistributionResultMapper(
            new DimensionRegistry(),
            new AnalysisDimensionLabelResolver(
                $translator,
                $entityLabelResolver,
                new HospitalCohortLabelResolver($translator),
            ),
            new DescriptiveStatisticsCalculator(),
            new ExplorerMetricProfileRegistry(),
        );

        $gaQuery = new GenericAnalysisQuery(
            primaryDimensionKey: 'hospital_tier',
            scopeCriteria: StatisticsScopeCriteria::public(),
            periodBounds: new StatisticsPeriodBounds(null),
            metricKeys: ['beds_distribution'],
        );
        $query = new AnalysisQuery(
            dataSourceKey: AnalysisDataSourceKey::Hospitals,
            metricKeys: [AnalysisMetricKey::BedsDistribution],
            visualMetricKey: AnalysisMetricKey::BedsDistribution,
            rowAxis: AnalysisAxisRef::breakdown(AnalysisDimensionKey::HospitalTier->value),
            columnAxis: null,
            scopeCriteria: StatisticsScopeCriteria::public(),
            periodBounds: new StatisticsPeriodBounds(null),
        );

        $rows = $mapper->map([
            ['bucket' => 'tier_a', 'value' => 10],
            ['bucket' => 'tier_a', 'value' => 30],
            ['bucket' => 'tier_b', 'value' => 100],
        ], $gaQuery, $query);

        self::assertCount(2, $rows);
        self::assertSame('tier_a', $rows[0]->bucket);
        self::assertNotNull($rows[0]->boxPlot);
        self::assertSame(2, $rows[0]->boxPlot->count);
        self::assertSame(20.0, $rows[0]->boxPlot->median);
        self::assertSame(100.0, $rows[1]->boxPlot->median);
    }

    public function testTheBoxesOfAPluginDimensionKeepThePluginsBucketOrder(): void
    {
        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(static fn (string $id): string => $id);
        $entityLabelResolver = $this->createStub(GenericAnalysisEntityLabelResolverInterface::class);
        $entityLabelResolver->method('supports')->willReturn(false);
        $provider = new class implements EncounterFactSourceProviderInterface {
            #[\Override]
            public static function factSources(): array
            {
                return [new EncounterFactSource(
                    pluginKey: 'stay',
                    key: 'stay.stay',
                    table: 'stay_facts',
                    label: new TranslatableMessage('Stay record'),
                    dimensions: [new FactDimension('stay.class', 'class', new TranslatableMessage('Length of stay'), [
                        new FactBucket('under', new TranslatableMessage('under')),
                        new FactBucket('over', new TranslatableMessage('over')),
                    ])],
                    measures: [new FactMeasure('stay.minutes', 'minutes', new TranslatableMessage('Minutes'))],
                    pluginRecord: true,
                )];
            }
        };

        $mapper = new HospitalsDistributionResultMapper(
            new DimensionRegistry(new EncounterFactSourceRegistry([$provider])),
            new AnalysisDimensionLabelResolver($translator, $entityLabelResolver, new HospitalCohortLabelResolver($translator)),
            new DescriptiveStatisticsCalculator(),
            new ExplorerMetricProfileRegistry(),
        );

        $rows = $mapper->map(
            [['bucket' => 'over', 'value' => 9000], ['bucket' => 'under', 'value' => 60]],
            new GenericAnalysisQuery(
                primaryDimensionKey: 'stay.class',
                scopeCriteria: StatisticsScopeCriteria::public(),
                periodBounds: new StatisticsPeriodBounds(null),
                measureKey: 'stay.minutes',
            ),
            new AnalysisQuery(
                dataSourceKey: AnalysisDataSourceKey::Allocations,
                metricKeys: [AnalysisMetricKey::MeasureDistribution],
                visualMetricKey: AnalysisMetricKey::MeasureDistribution,
                rowAxis: AnalysisAxisRef::breakdown('stay.class'),
                columnAxis: null,
                scopeCriteria: StatisticsScopeCriteria::public(),
                periodBounds: new StatisticsPeriodBounds(null),
                measureKey: 'stay.minutes',
            ),
        );

        self::assertSame(['under', 'over'], array_map(static fn (AnalysisResultRow $row): string => $row->bucket, $rows));
    }

    public function testCastsNumericBucketKeysToString(): void
    {
        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(static fn (string $id): string => $id);

        $entityLabelResolver = $this->createStub(GenericAnalysisEntityLabelResolverInterface::class);
        $entityLabelResolver->method('supports')->willReturn(false);

        $mapper = new HospitalsDistributionResultMapper(
            new DimensionRegistry(),
            new AnalysisDimensionLabelResolver(
                $translator,
                $entityLabelResolver,
                new HospitalCohortLabelResolver($translator),
            ),
            new DescriptiveStatisticsCalculator(),
            new ExplorerMetricProfileRegistry(),
        );

        $gaQuery = new GenericAnalysisQuery(
            primaryDimensionKey: 'urgency',
            scopeCriteria: StatisticsScopeCriteria::public(),
            periodBounds: new StatisticsPeriodBounds(null),
            metricKeys: ['transport_time_distribution'],
        );
        $query = new AnalysisQuery(
            dataSourceKey: AnalysisDataSourceKey::Allocations,
            metricKeys: [AnalysisMetricKey::TransportTimeDistribution],
            visualMetricKey: AnalysisMetricKey::TransportTimeDistribution,
            rowAxis: AnalysisAxisRef::breakdown(AnalysisDimensionKey::Urgency->value),
            columnAxis: null,
            scopeCriteria: StatisticsScopeCriteria::public(),
            periodBounds: new StatisticsPeriodBounds(null),
        );

        $rows = $mapper->map([
            ['bucket' => 1, 'value' => 20.0],
            ['bucket' => 1, 'value' => 40.0],
        ], $gaQuery, $query);

        self::assertCount(1, $rows);
        self::assertSame('1', $rows[0]->bucket);
        self::assertSame(30.0, $rows[0]->boxPlot?->median);
    }

    /**
     * #3286: "No" is the bucket "0", the key the small-cell rule uses for the same cell.
     */
    public function testMapsYesNoValuesToTheKeysOfTheSmallCellRule(): void
    {
        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnArgument(0);
        $entityLabelResolver = $this->createStub(GenericAnalysisEntityLabelResolverInterface::class);
        $entityLabelResolver->method('supports')->willReturn(false);

        $mapper = new HospitalsDistributionResultMapper(
            new DimensionRegistry(),
            new AnalysisDimensionLabelResolver($translator, $entityLabelResolver, new HospitalCohortLabelResolver($translator)),
            new DescriptiveStatisticsCalculator(),
            new ExplorerMetricProfileRegistry(),
        );

        $rows = $mapper->map(
            [
                ['bucket' => true, 'series' => false, 'value' => 20.0],
                ['bucket' => false, 'series' => true, 'value' => 40.0],
                ['bucket' => null, 'series' => true, 'value' => 60.0],
            ],
            new GenericAnalysisQuery(
                primaryDimensionKey: 'resus',
                scopeCriteria: StatisticsScopeCriteria::public(),
                periodBounds: new StatisticsPeriodBounds(null),
                seriesDimensionKey: 'cpr',
                metricKeys: ['transport_time_distribution'],
            ),
            new AnalysisQuery(
                dataSourceKey: AnalysisDataSourceKey::Allocations,
                metricKeys: [AnalysisMetricKey::TransportTimeDistribution],
                visualMetricKey: AnalysisMetricKey::TransportTimeDistribution,
                rowAxis: AnalysisAxisRef::breakdown(AnalysisDimensionKey::Resus->value),
                columnAxis: AnalysisAxisRef::breakdown(AnalysisDimensionKey::Cpr->value),
                scopeCriteria: StatisticsScopeCriteria::public(),
                periodBounds: new StatisticsPeriodBounds(null),
            ),
        );

        self::assertSame(
            [['0', '1', 40.0], ['1', '0', 20.0]],
            array_map(static fn (AnalysisResultRow $row): array => [$row->bucket, $row->seriesKey, $row->boxPlot?->median], $rows),
        );
    }

    public function testMapsRawValuesIntoBoxPlotRowsPerBucketAndSeries(): void
    {
        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(static fn (string $id): string => $id);

        $entityLabelResolver = $this->createStub(GenericAnalysisEntityLabelResolverInterface::class);
        $entityLabelResolver->method('supports')->willReturn(false);

        $mapper = new HospitalsDistributionResultMapper(
            new DimensionRegistry(),
            new AnalysisDimensionLabelResolver(
                $translator,
                $entityLabelResolver,
                new HospitalCohortLabelResolver($translator),
            ),
            new DescriptiveStatisticsCalculator(),
            new ExplorerMetricProfileRegistry(),
        );

        $gaQuery = new GenericAnalysisQuery(
            primaryDimensionKey: 'urgency',
            scopeCriteria: StatisticsScopeCriteria::public(),
            periodBounds: new StatisticsPeriodBounds(null),
            seriesDimensionKey: 'gender',
            metricKeys: ['transport_time_distribution'],
        );
        $query = new AnalysisQuery(
            dataSourceKey: AnalysisDataSourceKey::Allocations,
            metricKeys: [AnalysisMetricKey::TransportTimeDistribution],
            visualMetricKey: AnalysisMetricKey::TransportTimeDistribution,
            rowAxis: AnalysisAxisRef::breakdown(AnalysisDimensionKey::Urgency->value),
            columnAxis: AnalysisAxisRef::breakdown(AnalysisDimensionKey::Gender->value),
            scopeCriteria: StatisticsScopeCriteria::public(),
            periodBounds: new StatisticsPeriodBounds(null),
        );

        $rows = $mapper->map([
            ['bucket' => 1, 'series' => 1, 'value' => 20.0],
            ['bucket' => 1, 'series' => 1, 'value' => 40.0],
            ['bucket' => 1, 'series' => 2, 'value' => 60.0],
        ], $gaQuery, $query);

        self::assertCount(2, $rows);
        self::assertSame('1', $rows[0]->bucket);
        self::assertSame('1', $rows[0]->seriesKey);
        self::assertSame(30.0, $rows[0]->boxPlot?->median);
        self::assertSame('2', $rows[1]->seriesKey);
        self::assertSame(60.0, $rows[1]->boxPlot?->median);
    }
}
