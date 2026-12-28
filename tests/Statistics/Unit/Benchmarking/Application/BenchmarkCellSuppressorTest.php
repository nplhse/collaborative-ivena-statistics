<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\Benchmarking\Application;

use App\Statistics\Application\CellSuppression\CellSuppressionContext;
use App\Statistics\Application\CellSuppression\CellSuppressionLabel;
use App\Statistics\Application\DTO\StatisticsPeriodBounds;
use App\Statistics\Application\DTO\StatisticsScopeCriteria;
use App\Statistics\Benchmarking\Application\BenchmarkCellSuppressor;
use App\Statistics\Benchmarking\Application\BenchmarkHeatmapBuilder;
use App\Statistics\Benchmarking\Application\BenchmarkInsightProvider;
use App\Statistics\Benchmarking\Application\BenchmarkMetricBuilder;
use App\Statistics\Benchmarking\Application\BenchmarkReportService;
use App\Statistics\Benchmarking\Application\DTO\BenchmarkCriteria;
use App\Statistics\Benchmarking\Application\DTO\BenchmarkDistribution;
use App\Statistics\Benchmarking\Application\DTO\BenchmarkMetric;
use App\Statistics\Benchmarking\Application\DTO\BenchmarkMetricFormat;
use App\Statistics\Benchmarking\Application\DTO\BenchmarkMetricKey;
use App\Statistics\Benchmarking\Application\DTO\BenchmarkReport;
use App\Statistics\Benchmarking\Infrastructure\Query\Dto\BenchmarkAggregationResult;
use App\Statistics\Benchmarking\Infrastructure\Query\Dto\BenchmarkDistributionRow;
use App\Statistics\Benchmarking\Infrastructure\Query\Dto\BenchmarkSideCounts;
use App\Tests\Statistics\Unit\Benchmarking\Stub\FixedBenchmarkAggregationProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\IdentityTranslator;

/**
 * Primary side: 120 cases from foreign hospitals 1–3; cath lab 4 cases (too few), resuscitation bay 40 cases from
 * hospital 1 only (too few hospitals). Transport type: ground 110 (hospitals 1–3), air 10 (hospitals 1–2, too few
 * hospitals), so ground is hidden as well. The comparison side has hospitals 1–5 everywhere and is shown.
 */
final class BenchmarkCellSuppressorTest extends TestCase
{
    /**
     * @return iterable<string, array{BenchmarkMetricKey, ?string}>
     */
    public static function metricLabels(): iterable
    {
        yield 'cath lab with too few cases' => [BenchmarkMetricKey::Cathlab, 'stats.cell_suppression.cases'];
        yield 'resuscitation bay with too few hospitals' => [BenchmarkMetricKey::Resus, 'stats.cell_suppression.hospitals'];
        yield 'total is shown' => [BenchmarkMetricKey::Total, null];
    }

    #[DataProvider('metricLabels')]
    public function testOnlyThePrimarySideOfAMetricIsHidden(BenchmarkMetricKey $key, ?string $expectedPrimaryLabel): void
    {
        $report = $this->report(new CellSuppressionContext([9]));

        $metric = $this->metric($report, $key);
        self::assertSame([$expectedPrimaryLabel, null], [$metric->primarySuppressionLabel, $metric->comparisonSuppressionLabel]);
    }

    public function testAHiddenMetricLosesItsValueAndItsComparison(): void
    {
        $report = $this->report(new CellSuppressionContext([9]));

        $cathlab = $this->metric($report, BenchmarkMetricKey::Cathlab);
        self::assertSame([0.0, null, 0.0], [$cathlab->primaryValue, $cathlab->ratio, $cathlab->absoluteDelta]);
    }

    public function testTheHeaderTotalIsShown(): void
    {
        $report = $this->report(new CellSuppressionContext([9]));

        self::assertNull($report->header->primaryTotalSuppressionLabel);
    }

    public function testTransportTypeBucketsAreHiddenIncludingTheComplementaryOne(): void
    {
        $report = $this->report(new CellSuppressionContext([9]));

        self::assertSame(
            ['1' => ['stats.cell_suppression.complementary', null, 0.0], '2' => ['stats.cell_suppression.hospitals', null, 0.0]],
            $this->buckets($report->transportType),
        );
    }

    public function testResourceProfileBucketsAreHidden(): void
    {
        $report = $this->report(new CellSuppressionContext([9]));

        self::assertSame(
            ['cathlab' => ['stats.cell_suppression.cases', null, 0.0], 'resus' => ['stats.cell_suppression.hospitals', null, 0.0]],
            $this->buckets($report->resourceProfile),
        );
    }

    public function testAdministratorsSeeEveryCell(): void
    {
        $report = $this->report(CellSuppressionContext::none());

        self::assertNull($this->metric($report, BenchmarkMetricKey::Cathlab)->primarySuppressionLabel);
        self::assertSame(4, $this->metric($report, BenchmarkMetricKey::Cathlab)->primaryNumerator);
    }

    /**
     * Primary side: 8 cases from foreign hospitals 1–3, so its total shows "< 10"; the comparison side has 1000 cases
     * from hospitals 1–5 and is shown (#2790).
     */
    public function testMeansAndMediansFollowAHiddenTotal(): void
    {
        $suppressor = new BenchmarkCellSuppressor(new CellSuppressionLabel(new IdentityTranslator()));
        $metrics = $suppressor->metrics(
            [
                new BenchmarkMetric(BenchmarkMetricKey::Total, 8.0, 1000.0, -992.0, -99.2, 0.008, BenchmarkMetricFormat::Count, 8, 8, 1000, 1000),
                new BenchmarkMetric(BenchmarkMetricKey::MedianAge, 71.0, 62.0, 9.0, 14.5, 1.15, BenchmarkMetricFormat::Years),
                new BenchmarkMetric(BenchmarkMetricKey::MeanTransport, 18.5, 14.0, 4.5, 32.1, 1.32, BenchmarkMetricFormat::Minutes),
            ],
            new CellSuppressionContext([9], ['total' => [1, 2, 3]]),
            new CellSuppressionContext([9], ['total' => [1, 2, 3, 4, 5]]),
        );

        foreach ([1 => 62.0, 2 => 14.0] as $index => $comparisonValue) {
            $metric = $metrics[$index];
            self::assertSame(
                [null, $comparisonValue, null, null, 'stats.cell_suppression.cases', null],
                [$metric->primaryValue, $metric->comparisonValue, $metric->absoluteDelta, $metric->ratio, $metric->primarySuppressionLabel, $metric->comparisonSuppressionLabel],
            );
        }
    }

    /**
     * Both sides have 50 cases from foreign hospitals 1–3, so the totals are shown (#2869). Primary: 4 cases have an
     * age, and 40 a valid transport time, but only from hospitals 1–2. Comparison: 37 ages and 45 transport times,
     * each from hospitals 1–3.
     */
    public function testMeansAndMediansAreJudgedByTheirValues(): void
    {
        $suppressor = new BenchmarkCellSuppressor(new CellSuppressionLabel(new IdentityTranslator()));
        $metrics = $suppressor->metrics(
            [
                new BenchmarkMetric(BenchmarkMetricKey::Total, 50.0, 50.0, 0.0, 0.0, 1.0, BenchmarkMetricFormat::Count, 50, 50, 50, 50),
                new BenchmarkMetric(BenchmarkMetricKey::MedianAge, 71.0, 62.0, 9.0, 14.5, 1.15, BenchmarkMetricFormat::Years, primaryObservations: 4, comparisonObservations: 37),
                new BenchmarkMetric(BenchmarkMetricKey::MeanTransport, 18.5, 14.0, 4.5, 32.1, 1.32, BenchmarkMetricFormat::Minutes, primaryObservations: 40, comparisonObservations: 45),
            ],
            new CellSuppressionContext([9], ['total' => [1, 2, 3], 'age_valid' => [1, 2, 3], 'transport_valid' => [1, 2]]),
            new CellSuppressionContext([9], ['total' => [1, 2, 3], 'age_valid' => [1, 2, 3], 'transport_valid' => [1, 2, 3]]),
        );

        self::assertNull($metrics[0]->primarySuppressionLabel);
        foreach ([1 => [62.0, 'stats.cell_suppression.observations.cases', 37], 2 => [14.0, 'stats.cell_suppression.observations.hospitals', 45]] as $index => [$comparisonValue, $label, $comparisonObservations]) {
            $metric = $metrics[$index];
            self::assertSame(
                [null, $comparisonValue, null, $label, null, null, $comparisonObservations],
                [$metric->primaryValue, $metric->comparisonValue, $metric->absoluteDelta, $metric->primarySuppressionLabel, $metric->comparisonSuppressionLabel, $metric->primaryObservations, $metric->comparisonObservations],
            );
        }
    }

    /**
     * #2996: neither side has a case with an age. The primary total of 8 is hidden, so its missing age must not show;
     * the comparison total of 50 is shown.
     */
    public function testAHiddenSideDoesNotTellThatItsValuesAreMissing(): void
    {
        $suppressor = new BenchmarkCellSuppressor(new CellSuppressionLabel(new IdentityTranslator()));
        $metrics = $suppressor->metrics(
            [
                new BenchmarkMetric(BenchmarkMetricKey::Total, 8.0, 50.0, -42.0, -84.0, 0.16, BenchmarkMetricFormat::Count, 8, 8, 50, 50),
                new BenchmarkMetric(BenchmarkMetricKey::MedianAge, null, null, null, null, null, BenchmarkMetricFormat::Years, primaryObservations: 0, comparisonObservations: 0, primaryMissing: true, comparisonMissing: true),
            ],
            new CellSuppressionContext([9], ['total' => [1, 2, 3]]),
            new CellSuppressionContext([9], ['total' => [1, 2, 3]]),
        );

        self::assertSame(
            ['stats.cell_suppression.cases', false, null, true],
            [$metrics[1]->primarySuppressionLabel, $metrics[1]->primaryMissing, $metrics[1]->comparisonSuppressionLabel, $metrics[1]->comparisonMissing],
        );
    }

    public function testAdministratorsSeeMeansAndMediansFromFewValues(): void
    {
        $suppressor = new BenchmarkCellSuppressor(new CellSuppressionLabel(new IdentityTranslator()));
        $median = new BenchmarkMetric(BenchmarkMetricKey::MedianAge, 71.0, 62.0, 9.0, 14.5, 1.15, BenchmarkMetricFormat::Years, primaryObservations: 4, comparisonObservations: 37);

        self::assertSame([$median], $suppressor->metrics([$median], CellSuppressionContext::none(), CellSuppressionContext::none()));
    }

    /**
     * Totals of 50 are shown on both sides, but the primary side has only 4 ages and 4 transport times (#2869).
     */
    public function testInsightsOnMeansAndMediansAreLeftOutWithTooFewValues(): void
    {
        $suppressor = new BenchmarkCellSuppressor(new CellSuppressionLabel(new IdentityTranslator()));
        $aggregation = new BenchmarkAggregationResult(
            new BenchmarkSideCounts(50, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 80.0, 30.0, 31.0, 4, 4),
            new BenchmarkSideCounts(50, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 62.0, 14.0, 15.0, 45, 45),
            [],
            ['total' => [1, 2, 3], 'age_valid' => [1, 2, 3], 'transport_valid' => [1, 2, 3]],
            ['total' => [1, 2, 3], 'age_valid' => [1, 2, 3], 'transport_valid' => [1, 2, 3]],
        );
        [$primary, $comparison] = $suppressor->contexts($aggregation, [9]) ?? throw new \LogicException('restricted viewer');

        foreach (['age_old', 'age_young', 'transport_time_long', 'transport_time_short'] as $insightId) {
            self::assertFalse($suppressor->keepsInsight($insightId, $aggregation, $primary, $comparison), $insightId);
        }
    }

    public function testInsightsOnMeansAndMediansAreLeftOutWithAHiddenTotal(): void
    {
        $suppressor = new BenchmarkCellSuppressor(new CellSuppressionLabel(new IdentityTranslator()));
        $aggregation = new BenchmarkAggregationResult(
            new BenchmarkSideCounts(8, 4, 2, 0, 0, 0, 0, 0, 0, 2, 4, 4, 4, 2, 2, 2, 4, 4, 0, 71.0, 18.5, 19.0),
            new BenchmarkSideCounts(1000, 500, 300, 200, 100, 100, 100, 0, 0, 100, 300, 300, 400, 250, 250, 250, 500, 500, 0, 62.0, 14.0, 15.0),
            [],
            ['total' => [1, 2, 3]],
            ['total' => [1, 2, 3, 4, 5]],
        );
        [$primary, $comparison] = $suppressor->contexts($aggregation, [9]) ?? throw new \LogicException('restricted viewer');

        foreach (['age_old', 'age_young', 'transport_time_long', 'transport_time_short'] as $insightId) {
            self::assertFalse($suppressor->keepsInsight($insightId, $aggregation, $primary, $comparison), $insightId);
        }
    }

    private function report(CellSuppressionContext $cells): BenchmarkReport
    {
        $foreign = [1, 2, 3, 4, 5];
        $aggregation = new BenchmarkAggregationResult(
            new BenchmarkSideCounts(120, 60, 40, 4, 20, 20, 20, 0, 0, 20, 40, 40, 40, 30, 30, 30, 60, 60, 0, 60.0, 40.0, 41.0),
            new BenchmarkSideCounts(1000, 500, 300, 200, 100, 100, 100, 0, 0, 100, 300, 300, 400, 250, 250, 250, 500, 500, 0, 62.0, 40.0, 42.0),
            [
                new BenchmarkDistributionRow('transport_type', '1', null, 110, 900),
                new BenchmarkDistributionRow('transport_type', '2', null, 10, 100),
            ],
            [
                'total' => [1, 2, 3],
                'with_physician' => [1, 2, 3],
                'resus' => [1],
                'cathlab' => [1, 2, 3],
                'transport_type.1' => [1, 2, 3],
                'transport_type.2' => [1, 2],
            ],
            [
                'total' => $foreign,
                'with_physician' => $foreign,
                'resus' => $foreign,
                'cathlab' => $foreign,
                'transport_type.1' => $foreign,
                'transport_type.2' => $foreign,
            ],
        );

        $service = new BenchmarkReportService(
            new FixedBenchmarkAggregationProvider($aggregation),
            new BenchmarkMetricBuilder(),
            new BenchmarkHeatmapBuilder(new IdentityTranslator()),
            new BenchmarkInsightProvider(),
            new BenchmarkCellSuppressor(new CellSuppressionLabel(new IdentityTranslator())),
        );

        return $service->build(new BenchmarkCriteria(
            StatisticsScopeCriteria::public(),
            StatisticsScopeCriteria::public(),
            new StatisticsPeriodBounds(null),
            new StatisticsPeriodBounds(null),
            'Primary',
            'Comparison',
            '2024',
            '2024',
        ), null, $cells);
    }

    private function metric(BenchmarkReport $report, BenchmarkMetricKey $key): BenchmarkMetric
    {
        foreach ($report->kpiMetrics as $metric) {
            if ($metric->key === $key) {
                return $metric;
            }
        }

        self::fail('Missing metric '.$key->value);
    }

    /**
     * @return array<string, array{?string, ?string, float}>
     */
    private function buckets(BenchmarkDistribution $distribution): array
    {
        $buckets = [];
        foreach ($distribution->buckets as $bucket) {
            $buckets[$bucket->key] = [$bucket->primarySuppressionLabel, $bucket->comparisonSuppressionLabel, $bucket->primaryShare];
        }

        return $buckets;
    }
}
