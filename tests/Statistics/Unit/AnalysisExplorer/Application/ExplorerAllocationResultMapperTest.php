<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\AnalysisExplorer\Application;

use App\Statistics\AnalysisExplorer\Application\AnalysisDimensionLabelResolver;
use App\Statistics\AnalysisExplorer\Application\ExplorerAllocationResultMapper;
use App\Statistics\AnalysisExplorer\Application\ExplorerMetricKeyMapper;
use App\Statistics\AnalysisExplorer\Domain\AnalysisQuery;
use App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisAxisRef;
use App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisResultRow;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDataSourceKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDimensionGrain;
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
use App\Statistics\GenericAnalysis\Application\Contract\GenericAnalysisEntityLabelResolverInterface;
use App\Statistics\GenericAnalysis\Domain\DTO\AnalysisResult;
use App\Statistics\GenericAnalysis\Domain\DTO\AnalysisResultRow as GenericAnalysisResultRow;
use App\Statistics\GenericAnalysis\Registry\DimensionRegistry;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatorInterface;

final class ExplorerAllocationResultMapperTest extends TestCase
{
    public function testFillsMissingDaysInsideAClosedMonth(): void
    {
        $mapped = $this->mapper()->map(
            $this->analysisResult('day', [
                new GenericAnalysisResultRow('2024-04-01', ['count' => 12]),
                new GenericAnalysisResultRow('2024-04-03', ['count' => 17]),
            ]),
            $this->enriched([
                ['2024-04-01', 12],
                ['2024-04-03', 17],
            ]),
            $this->query(
                AnalysisAxisRef::time(AnalysisDimensionGrain::Day),
                new StatisticsPeriodBounds(
                    new \DateTimeImmutable('2024-04-01 00:00:00'),
                    new \DateTimeImmutable('2024-05-01 00:00:00'),
                ),
            ),
        );

        self::assertCount(30, $mapped);
        self::assertSame('2024-04-01', $mapped[0]->bucket);
        self::assertSame(12, $mapped[0]->valueFor(AnalysisMetricKey::AllocationCount));
        self::assertSame('2024-04-02', $mapped[1]->bucket);
        self::assertSame(0, $mapped[1]->valueFor(AnalysisMetricKey::AllocationCount));
        self::assertSame('2024-04-03', $mapped[2]->bucket);
        self::assertSame(17, $mapped[2]->valueFor(AnalysisMetricKey::AllocationCount));
        self::assertSame('2024-04-30', $mapped[29]->bucket);
        self::assertNull($mapped[1]->seriesKey);
    }

    public function testFillsMissingMonthsAndSeriesInsideAClosedQuarter(): void
    {
        $mapped = $this->mapper()->map(
            $this->analysisResult('month', [
                new GenericAnalysisResultRow(4, ['count' => 10], '1'),
                new GenericAnalysisResultRow(6, ['count' => 8], '2'),
            ], 'gender'),
            $this->enriched([
                [4, 10, '1'],
                [6, 8, '2'],
            ]),
            $this->query(
                AnalysisAxisRef::time(AnalysisDimensionGrain::Month),
                new StatisticsPeriodBounds(
                    new \DateTimeImmutable('2024-04-01 00:00:00'),
                    new \DateTimeImmutable('2024-07-01 00:00:00'),
                ),
                AnalysisAxisRef::breakdown(AnalysisDimensionKey::Gender->value),
            ),
        );

        $buckets = array_map(static fn (AnalysisResultRow $row): string => $row->bucket, $mapped);
        self::assertSame(['4', '4', '5', '5', '6', '6'], $buckets);
        self::assertSame(10, $this->metricAt($mapped, '4', '1'));
        self::assertSame(0, $this->metricAt($mapped, '4', '2'));
        self::assertSame(0, $this->metricAt($mapped, '5', '1'));
        self::assertSame(0, $this->metricAt($mapped, '5', '2'));
        self::assertSame(0, $this->metricAt($mapped, '6', '1'));
        self::assertSame(8, $this->metricAt($mapped, '6', '2'));
    }

    public function testAFilledDayHasNoCasesAndNoRate(): void
    {
        $rows = [new GenericAnalysisResultRow('2024-04-01', ['count' => 12, 'resus_rate' => 0.0])];
        $mapped = $this->mapper()->map(
            $this->analysisResult('day', $rows),
            [['row' => $rows[0], 'derivedMetrics' => []]],
            $this->query(
                AnalysisAxisRef::time(AnalysisDimensionGrain::Day),
                new StatisticsPeriodBounds(new \DateTimeImmutable('2024-04-01 00:00:00'), new \DateTimeImmutable('2024-05-01 00:00:00')),
                metricKeys: [AnalysisMetricKey::AllocationCount, AnalysisMetricKey::ResusRate],
            ),
        );

        // #2996: 0 % of 12 cases is a result, a rate of 0 cases is not defined.
        self::assertSame(['allocation_count' => 12, 'resus_rate' => 0.0], $mapped[0]->metricValues);
        self::assertSame(['allocation_count' => 0], $mapped[1]->metricValues);
    }

    public function testFilledMonthsKeepTheOrderOfTheColumnValues(): void
    {
        $mapped = $this->mapper()->map(
            $this->analysisResult('month', [
                new GenericAnalysisResultRow(4, ['count' => 8], '2'),
                new GenericAnalysisResultRow(5, ['count' => 10], '1'),
            ], 'gender'),
            $this->enriched([
                [4, 8, '2'],
                [5, 10, '1'],
            ]),
            $this->query(
                AnalysisAxisRef::time(AnalysisDimensionGrain::Month),
                new StatisticsPeriodBounds(
                    new \DateTimeImmutable('2024-04-01 00:00:00'),
                    new \DateTimeImmutable('2024-06-01 00:00:00'),
                ),
                AnalysisAxisRef::breakdown(AnalysisDimensionKey::Gender->value),
            ),
        );

        self::assertSame(
            [['4', '1'], ['4', '2'], ['5', '1'], ['5', '2']],
            array_map(static fn (AnalysisResultRow $row): array => [$row->bucket, $row->seriesKey], $mapped),
        );
    }

    public function testMonthsWithTheirYearRunFromTheFirstObservedToTheRunningMonth(): void
    {
        $mapped = $this->mapper()->map(
            $this->analysisResult('calendar_month', []),
            $this->enriched([[202511, 5], [202602, 7]]),
            $this->query(AnalysisAxisRef::time(AnalysisDimensionGrain::CalendarMonth), new StatisticsPeriodBounds(null)),
        );

        self::assertSame(
            ['Nov 2025' => 5, 'Dec 2025' => 0, 'Jan 2026' => 0, 'Feb 2026' => 7, 'Mar 2026' => 0, 'Apr 2026' => 0, 'May 2026' => 0],
            array_column(array_map(static fn (AnalysisResultRow $row): array => [$row->bucketLabel, $row->valueFor(AnalysisMetricKey::AllocationCount)], $mapped), 1, 0),
        );
    }

    public function testDaysOfTwoYearsShowTheirYear(): void
    {
        $mapped = $this->mapper()->map(
            $this->analysisResult('day', []),
            $this->enriched([['2025-12-31', 1], ['2026-01-01', 2]]),
            $this->query(AnalysisAxisRef::time(AnalysisDimensionGrain::Day), new StatisticsPeriodBounds(null)),
        );

        self::assertSame(['31.12.2025', '01.01.2026'], [$mapped[0]->bucketLabel, $mapped[1]->bucketLabel]);
    }

    public function testAClosedYearIsOnePeriod(): void
    {
        $mapped = $this->mapper()->map(
            $this->analysisResult('year', [
                new GenericAnalysisResultRow('2024', ['count' => 5]),
            ]),
            $this->enriched([['2024', 5]]),
            $this->query(
                AnalysisAxisRef::time(AnalysisDimensionGrain::Year),
                new StatisticsPeriodBounds(
                    new \DateTimeImmutable('2024-01-01 00:00:00'),
                    new \DateTimeImmutable('2025-01-01 00:00:00'),
                ),
            ),
        );

        self::assertCount(1, $mapped);
        self::assertSame('2024', $mapped[0]->bucket);
        self::assertSame(5, $mapped[0]->valueFor(AnalysisMetricKey::AllocationCount));
    }

    public function testSkipsZeroFillForDistributionProfiles(): void
    {
        $mapped = $this->mapper()->map(
            $this->analysisResult('day', [
                new GenericAnalysisResultRow('2024-04-01', ['count' => 12]),
            ]),
            $this->enriched([['2024-04-01', 12]]),
            new AnalysisQuery(
                dataSourceKey: AnalysisDataSourceKey::Allocations,
                metricKeys: [AnalysisMetricKey::TransportTimeDistribution],
                visualMetricKey: AnalysisMetricKey::TransportTimeDistribution,
                rowAxis: AnalysisAxisRef::time(AnalysisDimensionGrain::Day),
                columnAxis: null,
                scopeCriteria: StatisticsScopeCriteria::public(),
                periodBounds: new StatisticsPeriodBounds(
                    new \DateTimeImmutable('2024-04-01 00:00:00'),
                    new \DateTimeImmutable('2024-05-01 00:00:00'),
                ),
            ),
        );

        self::assertCount(1, $mapped);
        self::assertSame('2024-04-01', $mapped[0]->bucket);
    }

    public function testLeavesNonTemporalRowsUnchanged(): void
    {
        $mapped = $this->mapper()->map(
            $this->analysisResult('gender', [
                new GenericAnalysisResultRow(1, ['count' => 3]),
            ]),
            $this->enriched([[1, 3]]),
            $this->query(
                AnalysisAxisRef::breakdown(AnalysisDimensionKey::Gender->value),
                new StatisticsPeriodBounds(
                    new \DateTimeImmutable('2024-04-01 00:00:00'),
                    new \DateTimeImmutable('2024-05-01 00:00:00'),
                ),
            ),
        );

        self::assertCount(1, $mapped);
        self::assertSame('1', $mapped[0]->bucket);
        self::assertSame(3, $mapped[0]->valueFor(AnalysisMetricKey::AllocationCount));
    }

    public function testEmptyEnrichedRowsStayEmpty(): void
    {
        $mapped = $this->mapper()->map(
            new AnalysisResult(
                rows: [],
                grandTotal: 0,
                primaryDimensionKey: 'day',
                metricKeys: ['count'],
            ),
            [],
            $this->query(
                AnalysisAxisRef::time(AnalysisDimensionGrain::Day),
                new StatisticsPeriodBounds(
                    new \DateTimeImmutable('2024-04-01 00:00:00'),
                    new \DateTimeImmutable('2024-05-01 00:00:00'),
                ),
            ),
        );

        self::assertSame([], $mapped);
    }

    public function testHospitalPropertiesAreOrderedByMeaningOnBothAxes(): void
    {
        $mapped = $this->mapper()->map(
            $this->analysisResult('hospital_size', [
                new GenericAnalysisResultRow('Large', ['count' => 1], 'Mixed'),
                new GenericAnalysisResultRow('Large', ['count' => 2], 'Rural'),
                new GenericAnalysisResultRow('Medium', ['count' => 3], 'Urban'),
                new GenericAnalysisResultRow('Small', ['count' => 4], 'Rural'),
            ], 'hospital_location'),
            $this->enriched([['Large', 1, 'Mixed'], ['Large', 2, 'Rural'], ['Medium', 3, 'Urban'], ['Small', 4, 'Rural']]),
            $this->query(AnalysisAxisRef::breakdown('hospital_size'), new StatisticsPeriodBounds(null), AnalysisAxisRef::breakdown('hospital_location')),
        );

        self::assertSame(
            [['Small', 'Rural'], ['Medium', 'Urban'], ['Large', 'Rural'], ['Large', 'Mixed']],
            array_map(static fn (AnalysisResultRow $row): array => [$row->bucket, $row->seriesKey], $mapped),
        );
    }

    public function testPluginBucketsKeepThePluginOrderAndTheirLabels(): void
    {
        $mapped = $this->mapper($this->pluginRegistry())->map(
            $this->analysisResult('stay.class', [
                new GenericAnalysisResultRow('from_7_days', ['count' => 1]),
                new GenericAnalysisResultRow('short', ['count' => 4]),
                new GenericAnalysisResultRow('3_to_7_days', ['count' => 2]),
            ]),
            $this->enriched([['from_7_days', 1], ['short', 4], ['3_to_7_days', 2]]),
            $this->query(AnalysisAxisRef::breakdown('stay.class'), new StatisticsPeriodBounds(null)),
        );

        self::assertSame(['short', '3_to_7_days', 'from_7_days'], array_map(static fn (AnalysisResultRow $row): string => $row->bucket, $mapped));
        self::assertSame(['Short', '3 to 7 days', '7 days or more'], array_map(static fn (AnalysisResultRow $row): string => $row->bucketLabel, $mapped));
    }

    public function testAPluginSeriesKeepsTheOrderOfTheCoreBuckets(): void
    {
        $mapped = $this->mapper($this->pluginRegistry())->map(
            $this->analysisResult('gender', [
                new GenericAnalysisResultRow('2', ['count' => 1], 'from_7_days'),
                new GenericAnalysisResultRow('2', ['count' => 3], 'short'),
                new GenericAnalysisResultRow('1', ['count' => 2], 'short'),
            ], 'stay.class'),
            $this->enriched([['2', 1, 'from_7_days'], ['2', 3, 'short'], ['1', 2, 'short']]),
            $this->query(AnalysisAxisRef::breakdown('gender'), new StatisticsPeriodBounds(null), AnalysisAxisRef::breakdown('stay.class')),
        );

        self::assertSame(
            [['2', 'short'], ['2', 'from_7_days'], ['1', 'short']],
            array_map(static fn (AnalysisResultRow $row): array => [$row->bucket, $row->seriesKey], $mapped),
        );
    }

    private function pluginRegistry(): DimensionRegistry
    {
        $provider = new class implements EncounterFactSourceProviderInterface {
            #[\Override]
            public static function factSources(): array
            {
                return [new EncounterFactSource(
                    pluginKey: 'stay',
                    key: 'stay.stay',
                    table: 'stay_facts',
                    label: new TranslatableMessage('Stay'),
                    dimensions: [new FactDimension('stay.class', 'class', new TranslatableMessage('Length of stay'), [
                        new FactBucket('short', new TranslatableMessage('Short')),
                        new FactBucket('3_to_7_days', new TranslatableMessage('3 to 7 days')),
                        new FactBucket('from_7_days', new TranslatableMessage('7 days or more')),
                    ])],
                )];
            }
        };

        return new DimensionRegistry(new EncounterFactSourceRegistry([$provider]));
    }

    private function mapper(?DimensionRegistry $registry = null): ExplorerAllocationResultMapper
    {
        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('getLocale')->willReturn('en');
        $translator->method('trans')->willReturnCallback(
            static fn (string $id): string => $id,
        );

        $entityLabelResolver = $this->createStub(GenericAnalysisEntityLabelResolverInterface::class);
        $entityLabelResolver->method('supports')->willReturn(false);

        return new ExplorerAllocationResultMapper(
            $registry ?? new DimensionRegistry(),
            new AnalysisDimensionLabelResolver(
                $translator,
                $entityLabelResolver,
                new HospitalCohortLabelResolver($translator),
            ),
            new ExplorerMetricKeyMapper(),
            new MockClock('2026-05-15 10:00:00'),
        );
    }

    /**
     * @param list<GenericAnalysisResultRow> $rows
     */
    private function analysisResult(string $primaryDimensionKey, array $rows, ?string $seriesDimensionKey = null): AnalysisResult
    {
        return new AnalysisResult(
            rows: $rows,
            grandTotal: 0,
            primaryDimensionKey: $primaryDimensionKey,
            metricKeys: ['count'],
            seriesDimensionKey: $seriesDimensionKey,
        );
    }

    /**
     * @param list<array{0: int|string, 1: int, 2?: int|string}> $rows
     *
     * @return list<array{row: GenericAnalysisResultRow, derivedMetrics: array<string, float>}>
     */
    private function enriched(array $rows): array
    {
        $enriched = [];
        foreach ($rows as $row) {
            $enriched[] = [
                'row' => new GenericAnalysisResultRow($row[0], ['count' => $row[1]], $row[2] ?? null),
                'derivedMetrics' => [],
            ];
        }

        return $enriched;
    }

    /**
     * @param list<AnalysisMetricKey> $metricKeys
     */
    private function query(
        AnalysisAxisRef $rowAxis,
        StatisticsPeriodBounds $bounds,
        ?AnalysisAxisRef $columnAxis = null,
        array $metricKeys = [AnalysisMetricKey::AllocationCount],
    ): AnalysisQuery {
        return new AnalysisQuery(
            dataSourceKey: AnalysisDataSourceKey::Allocations,
            metricKeys: $metricKeys,
            visualMetricKey: AnalysisMetricKey::AllocationCount,
            rowAxis: $rowAxis,
            columnAxis: $columnAxis,
            scopeCriteria: StatisticsScopeCriteria::public(),
            periodBounds: $bounds,
        );
    }

    /**
     * @param list<AnalysisResultRow> $rows
     */
    private function metricAt(array $rows, string $bucket, string $seriesKey): int|float|null
    {
        foreach ($rows as $row) {
            if ($row->bucket === $bucket && $row->seriesKey === $seriesKey) {
                return $row->valueFor(AnalysisMetricKey::AllocationCount);
            }
        }

        self::fail(sprintf('Missing filled row for bucket %s and series %s.', $bucket, $seriesKey));
    }
}
