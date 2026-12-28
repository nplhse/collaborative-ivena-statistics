<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\Benchmarking\Application;

use App\Statistics\Benchmarking\Application\BenchmarkMetricBuilder;
use App\Statistics\Benchmarking\Application\DTO\BenchmarkMetricFormat;
use App\Statistics\Benchmarking\Application\DTO\BenchmarkMetricKey;
use App\Statistics\Benchmarking\Infrastructure\Query\Dto\BenchmarkAggregationResult;
use App\Statistics\Benchmarking\Infrastructure\Query\Dto\BenchmarkDistributionRow;
use App\Statistics\Benchmarking\Infrastructure\Query\Dto\BenchmarkSideCounts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BenchmarkMetricBuilderTest extends TestCase
{
    private BenchmarkMetricBuilder $builder;

    protected function setUp(): void
    {
        $this->builder = new BenchmarkMetricBuilder();
    }

    public function testBuildsRateMetricsWithRatio(): void
    {
        $result = new BenchmarkAggregationResult(
            new BenchmarkSideCounts(
                200, 120, 40, 20, 10, 8, 6, 0, 0, 4, 80, 60, 60,
                50, 40, 30, 100, 80, 0, 65.0, 45.0, 46.0,
            ),
            new BenchmarkSideCounts(
                1000, 400, 100, 50, 40, 30, 20, 0, 0, 10, 300, 400, 300,
                200, 180, 120, 520, 420, 0, 60.0, 40.0, 41.0,
            ),
            [],
        );

        $metrics = $this->builder->buildKpiMetrics($result);
        $physician = $this->findMetric($metrics, BenchmarkMetricKey::WithPhysician);

        self::assertNotNull($physician);
        self::assertSame(BenchmarkMetricFormat::Percent, $physician->format);
        self::assertSame(60.0, $physician->primaryValue);
        self::assertSame(40.0, $physician->comparisonValue);
        self::assertSame(1.5, $physician->ratio);
    }

    public function testRatioAndRelativeDeltaAreUndefinedWhenTheComparisonValueIsZero(): void
    {
        // Physician: 120 of 200 = 60 % against 0 of 1000 = 0 %. Delta +60 percentage points; ratio and relative
        // delta have no value (#1252) instead of 0.0.
        $result = new BenchmarkAggregationResult(
            new BenchmarkSideCounts(
                200, 120, 40, 20, 10, 8, 6, 0, 0, 4, 80, 60, 60,
                50, 40, 30, 100, 80, 0, 65.0, 45.0, 46.0,
            ),
            new BenchmarkSideCounts(
                1000, 0, 100, 50, 40, 30, 20, 0, 0, 10, 300, 400, 300,
                200, 180, 120, 520, 420, 0, 60.0, 40.0, 41.0,
            ),
            [],
        );

        $physician = $this->findMetric($this->builder->buildKpiMetrics($result), BenchmarkMetricKey::WithPhysician);

        self::assertNotNull($physician);
        self::assertSame(0.0, $physician->comparisonValue);
        self::assertSame(60.0, $physician->absoluteDelta);
        self::assertNull($physician->ratio);
        self::assertNull($physician->relativeDelta);
        self::assertFalse($physician->hasRatio());
    }

    /**
     * #1788: an empty primary period (0 cases) against 10 cases with median age 40, mean transport 15 min and
     * 4 of 10 with physician (40 %). The empty side has no value; differences and ratios are undefined.
     */
    /**
     * @return iterable<string, array{BenchmarkMetricKey, array{?float, ?float, ?float, ?float}}>
     */
    public static function emptySideMetrics(): iterable
    {
        // A count stays a count: 0 cases against 10.
        yield 'total' => [BenchmarkMetricKey::Total, [0.0, 10.0, -10.0, 0.0]];
        yield 'with physician' => [BenchmarkMetricKey::WithPhysician, [null, 40.0, null, null]];
        yield 'median age' => [BenchmarkMetricKey::MedianAge, [null, 40.0, null, null]];
        yield 'mean transport' => [BenchmarkMetricKey::MeanTransport, [null, 15.0, null, null]];
    }

    /**
     * @param array{?float, ?float, ?float, ?float} $expected primary value, comparison value, absolute delta, ratio
     */
    #[DataProvider('emptySideMetrics')]
    public function testEmptySideHasNoValueInsteadOfZero(BenchmarkMetricKey $key, array $expected): void
    {
        $result = new BenchmarkAggregationResult(
            BenchmarkSideCounts::empty(),
            new BenchmarkSideCounts(
                10, 4, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0,
                0, 0, 0, 0, 0, 0, 40.0, 15.0, 15.0,
            ),
            [],
        );

        $metric = $this->findMetric($this->builder->buildKpiMetrics($result), $key);

        self::assertNotNull($metric);
        self::assertSame($expected, [$metric->primaryValue, $metric->comparisonValue, $metric->absoluteDelta, $metric->ratio]);
    }

    public function testZeroOfSomeCasesIsAValueNotMissing(): void
    {
        // 0 of 10 with physician is 0 %, a real value; the comparison has 4 of 10 = 40 %.
        $result = new BenchmarkAggregationResult(
            new BenchmarkSideCounts(10, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 40.0, 15.0, 15.0),
            new BenchmarkSideCounts(10, 4, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 40.0, 15.0, 15.0),
            [],
        );

        $physician = $this->findMetric($this->builder->buildKpiMetrics($result), BenchmarkMetricKey::WithPhysician);

        self::assertNotNull($physician);
        self::assertSame([0.0, 40.0, -40.0, 0.0], [$physician->primaryValue, $physician->comparisonValue, $physician->absoluteDelta, $physician->ratio]);
    }

    public function testAMeanWithoutValuesIsMissingOnlyWhenTheSideHasCases(): void
    {
        // #2996: side A has 12 cases, none with an age or a valid transport time. Side B has no cases.
        $result = new BenchmarkAggregationResult(
            new BenchmarkSideCounts(12, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, null, null, null, 0, 0),
            BenchmarkSideCounts::empty(),
            [],
        );
        $metrics = $this->builder->buildKpiMetrics($result);

        foreach ([BenchmarkMetricKey::MedianAge, BenchmarkMetricKey::MeanTransport] as $key) {
            $metric = $this->findMetric($metrics, $key);
            self::assertNotNull($metric);
            self::assertSame([null, null, true, false], [$metric->primaryValue, $metric->comparisonValue, $metric->primaryMissing, $metric->comparisonMissing]);
        }
    }

    public function testMeansAndMediansCarryTheNumberOfTheirValues(): void
    {
        // 12 cases each; 9 and 11 of them have an age, 7 and 12 a valid transport time (#2869).
        $result = new BenchmarkAggregationResult(
            new BenchmarkSideCounts(12, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 70.0, 20.0, 21.0, 9, 7),
            new BenchmarkSideCounts(12, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 60.0, 15.0, 16.0, 11, 12),
            [],
        );
        $metrics = $this->builder->buildKpiMetrics($result);

        $age = $this->findMetric($metrics, BenchmarkMetricKey::MedianAge);
        $transport = $this->findMetric($metrics, BenchmarkMetricKey::MeanTransport);
        $total = $this->findMetric($metrics, BenchmarkMetricKey::Total);
        self::assertNotNull($age);
        self::assertNotNull($transport);
        self::assertNotNull($total);
        self::assertSame([9, 11], [$age->primaryObservations, $age->comparisonObservations]);
        self::assertSame([7, 12], [$transport->primaryObservations, $transport->comparisonObservations]);
        self::assertSame([null, null], [$total->primaryObservations, $total->comparisonObservations]);
    }

    public function testDistributionBucketRatioIsUndefinedWhenTheComparisonShareIsZero(): void
    {
        // Female: 30 of 90 against 0 of 500: share 33.3 % against 0 %, no ratio (#1252).
        $result = new BenchmarkAggregationResult(
            new BenchmarkSideCounts(90, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, null, null, null),
            new BenchmarkSideCounts(500, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, null, null, null),
            [
                new BenchmarkDistributionRow('gender', 'male', null, 60, 500),
                new BenchmarkDistributionRow('gender', 'female', null, 30, 0),
            ],
        );

        $buckets = $this->builder->buildGenderDistribution($result)->buckets;

        self::assertSame('female', $buckets[1]->key);
        self::assertSame(0.0, $buckets[1]->comparisonShare);
        self::assertNull($buckets[1]->ratio);
    }

    public function testBuildsIndicationMixWithMinimumCounts(): void
    {
        $result = new BenchmarkAggregationResult(
            new BenchmarkSideCounts(
                500, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0,
                0, 0, 0, 0, 0, 0, null, null, null,
            ),
            new BenchmarkSideCounts(
                5000, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0,
                0, 0, 0, 0, 0, 0, null, null, null,
            ),
            [
                new BenchmarkDistributionRow('indication', '10', 'STEMI', 50, 100),
                new BenchmarkDistributionRow('indication', '11', 'Too small', 5, 100),
            ],
        );

        $mix = $this->builder->buildIndicationMix($result);

        self::assertCount(1, $mix->buckets);
        self::assertSame('STEMI', $mix->buckets[0]->label);
    }

    public function testBuildsGenderDistributionWithoutUnknown(): void
    {
        $result = new BenchmarkAggregationResult(
            BenchmarkSideCounts::empty(),
            BenchmarkSideCounts::empty(),
            [
                new BenchmarkDistributionRow('gender', 'male', null, 60, 500),
                new BenchmarkDistributionRow('gender', 'female', null, 30, 400),
                new BenchmarkDistributionRow('gender', 'unknown', null, 10, 100),
            ],
        );

        $distribution = $this->builder->buildGenderDistribution($result);

        self::assertCount(2, $distribution->buckets);
        self::assertSame(['male', 'female'], array_map(static fn (\App\Statistics\Benchmarking\Application\DTO\BenchmarkDistributionBucket $bucket): string => $bucket->key, $distribution->buckets));
    }

    public function testBuildsResourcesDistributionWithCathlabAndResusOnly(): void
    {
        $result = new BenchmarkAggregationResult(
            new BenchmarkSideCounts(
                100, 0, 20, 10, 0, 0, 0, 0, 0, 0, 0, 0, 0,
                0, 0, 0, 0, 0, 0, null, null, null,
            ),
            new BenchmarkSideCounts(
                1000, 0, 200, 50, 0, 0, 0, 0, 0, 0, 0, 0, 0,
                0, 0, 0, 0, 0, 0, null, null, null,
            ),
            [],
        );

        $distribution = $this->builder->buildResourcesDistribution($result);

        self::assertCount(2, $distribution->buckets);
        self::assertSame(['cathlab', 'resus'], array_map(static fn (\App\Statistics\Benchmarking\Application\DTO\BenchmarkDistributionBucket $bucket): string => $bucket->key, $distribution->buckets));
    }

    public function testBuildsClinicalFeaturesDistributionInOverviewOrder(): void
    {
        $result = new BenchmarkAggregationResult(
            new BenchmarkSideCounts(
                100, 80, 0, 0, 10, 8, 6, 2, 1, 5, 0, 0, 0,
                0, 0, 0, 0, 0, 0, null, null, null,
            ),
            BenchmarkSideCounts::empty(),
            [],
        );

        $distribution = $this->builder->buildClinicalFeaturesDistribution($result);

        self::assertSame(
            ['with_physician', 'cpr', 'ventilated', 'shock', 'pregnant', 'work_accident', 'infectious'],
            array_map(static fn (\App\Statistics\Benchmarking\Application\DTO\BenchmarkDistributionBucket $bucket): string => $bucket->key, $distribution->buckets),
        );
    }

    public function testDistributionSharesOfAnEmptySideHaveNoValue(): void
    {
        // #1788: 100 cases with 80 with physician (80 %) against an empty side: the empty side has no share, not 0 %.
        $result = new BenchmarkAggregationResult(
            new BenchmarkSideCounts(
                100, 80, 0, 0, 10, 8, 6, 2, 1, 5, 0, 0, 0,
                0, 0, 0, 0, 0, 0, null, null, null,
            ),
            BenchmarkSideCounts::empty(),
            [],
        );

        $bucket = $this->builder->buildClinicalFeaturesDistribution($result)->buckets[0];

        self::assertSame(['with_physician', 80.0, null, null], [$bucket->key, $bucket->primaryShare, $bucket->comparisonShare, $bucket->ratio]);
    }

    public function testBuildsAgeGroupDistributionInAscendingOrderWithAllBuckets(): void
    {
        $result = new BenchmarkAggregationResult(
            new BenchmarkSideCounts(
                100, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0,
                0, 0, 0, 0, 0, 0, null, null, null,
            ),
            BenchmarkSideCounts::empty(),
            [
                new BenchmarkDistributionRow('age_group', '60_69', null, 10, 0),
                new BenchmarkDistributionRow('age_group', '0_17', null, 5, 0),
            ],
        );

        $distribution = $this->builder->buildAgeGroupDistribution($result);

        self::assertSame(
            ['0_17', '18_29', '30_39', '40_49', '50_59', '60_69', '70_79', '80_89', '90_99'],
            array_map(static fn (\App\Statistics\Benchmarking\Application\DTO\BenchmarkDistributionBucket $bucket): string => $bucket->key, $distribution->buckets),
        );
        // 15 cases with an age (#1795): 5 / 15 and 10 / 15; the other 85 cases have no age and are left out.
        self::assertSame(round(500 / 15, 4), round($distribution->buckets[0]->primaryShare ?? 0.0, 4));
        self::assertSame(round(1000 / 15, 4), round($distribution->buckets[5]->primaryShare ?? 0.0, 4));
        self::assertSame(0.0, $distribution->buckets[1]->primaryShare);
    }

    public function testAgeGroupSharesLeaveOutCasesWithoutAge(): void
    {
        // #1795: 10 cases, 1 without age; 3 of the 9 with an age are 80–89 → 33.3 %, not 30 %; shares add up to 100 %.
        $result = new BenchmarkAggregationResult(
            new BenchmarkSideCounts(10, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, null, null, null),
            new BenchmarkSideCounts(10, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, null, null, null),
            [
                new BenchmarkDistributionRow('age_group', '80_89', null, 3, 3),
                new BenchmarkDistributionRow('age_group', '50_59', null, 6, 7),
                new BenchmarkDistributionRow('age_group', 'unknown', null, 1, 0),
            ],
        );

        $buckets = $this->builder->buildAgeGroupDistribution($result)->buckets;
        $shares = array_map(static fn (\App\Statistics\Benchmarking\Application\DTO\BenchmarkDistributionBucket $bucket): float => $bucket->primaryShare ?? 0.0, $buckets);

        self::assertSame([33.3, 30.0, 100.0], [round($buckets[7]->primaryShare ?? 0.0, 1), round($buckets[7]->comparisonShare ?? 0.0, 1), round(array_sum($shares), 1)]);
    }

    public function testBuildsTransportTimeDistributionInAscendingBucketOrder(): void
    {
        $result = new BenchmarkAggregationResult(
            new BenchmarkSideCounts(
                100, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0,
                0, 0, 0, 0, 0, 0, null, null, null,
            ),
            BenchmarkSideCounts::empty(),
            [
                new BenchmarkDistributionRow('transport_time', '50_60', null, 15, 0),
                new BenchmarkDistributionRow('transport_time', 'under_10', null, 5, 0),
            ],
        );

        $distribution = $this->builder->buildTransportTimeDistribution($result);

        self::assertSame(
            ['under_10', '10_20', '20_30', '30_40', '40_50', '50_60', 'over_60'],
            array_map(static fn (\App\Statistics\Benchmarking\Application\DTO\BenchmarkDistributionBucket $bucket): string => $bucket->key, $distribution->buckets),
        );
        self::assertSame(5.0, $distribution->buckets[0]->primaryShare);
        self::assertSame(15.0, $distribution->buckets[5]->primaryShare);
    }

    public function testBuildsTransportTypeDistributionWithGroundFirst(): void
    {
        $result = new BenchmarkAggregationResult(
            new BenchmarkSideCounts(
                100, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0,
                0, 0, 0, 0, 0, 0, null, null, null,
            ),
            BenchmarkSideCounts::empty(),
            [
                new BenchmarkDistributionRow('transport_type', '2', null, 20, 0),
                new BenchmarkDistributionRow('transport_type', '1', null, 80, 0),
            ],
        );

        $distribution = $this->builder->buildTransportTypeDistribution($result);

        self::assertSame(['1', '2'], array_map(static fn (\App\Statistics\Benchmarking\Application\DTO\BenchmarkDistributionBucket $bucket): string => $bucket->key, $distribution->buckets));
        self::assertSame('stats.indication.transport.ground', $distribution->buckets[0]->label);
        self::assertSame('stats.indication.transport.air', $distribution->buckets[1]->label);
        self::assertSame(80.0, $distribution->buckets[0]->primaryShare);
    }

    public function testBuildsUrgencyDayTimeAndShiftDistributions(): void
    {
        $result = new BenchmarkAggregationResult(
            BenchmarkSideCounts::empty(),
            BenchmarkSideCounts::empty(),
            [
                new BenchmarkDistributionRow('urgency', '1', null, 40, 400),
                new BenchmarkDistributionRow('day_time_bucket', '2', null, 10, 100),
                new BenchmarkDistributionRow('shift_bucket', '2', null, 20, 200),
            ],
        );

        $urgency = $this->builder->buildUrgencyDistribution($result);
        $dayTime = $this->builder->buildDayTimeBucketDistribution($result);
        $shift = $this->builder->buildShiftBucketDistribution($result);

        self::assertSame('1', $urgency->buckets[0]->key);
        self::assertSame('stats.benchmark.day_time.morning', $dayTime->buckets[0]->label);
        self::assertSame('stats.benchmark.shift.early', $shift->buckets[0]->label);
    }

    /**
     * The aggregation query has no ORDER BY; the buckets follow the defined order whatever order the rows come in (#2230).
     */
    public function testShareDistributionsFollowTheDefinedOrderNotTheRowOrder(): void
    {
        $result = new BenchmarkAggregationResult(
            BenchmarkSideCounts::empty(),
            BenchmarkSideCounts::empty(),
            [
                new BenchmarkDistributionRow('urgency', '3', null, 10, 100),
                new BenchmarkDistributionRow('urgency', '1', null, 40, 400),
                new BenchmarkDistributionRow('urgency', '2', null, 30, 300),
                new BenchmarkDistributionRow('gender', 'other', null, 1, 10),
                new BenchmarkDistributionRow('gender', 'female', null, 30, 400),
                new BenchmarkDistributionRow('gender', 'male', null, 60, 500),
                new BenchmarkDistributionRow('shift_bucket', '3', null, 5, 50),
                new BenchmarkDistributionRow('shift_bucket', '1', null, 20, 200),
            ],
        );

        $keys = static fn (\App\Statistics\Benchmarking\Application\DTO\BenchmarkDistribution $distribution): array => array_map(
            static fn (\App\Statistics\Benchmarking\Application\DTO\BenchmarkDistributionBucket $bucket): string => $bucket->key,
            $distribution->buckets,
        );

        self::assertSame(['1', '2', '3'], $keys($this->builder->buildUrgencyDistribution($result)));
        self::assertSame(['male', 'female', 'other'], $keys($this->builder->buildGenderDistribution($result)));
        // Shifts in display order early (2), late (3), night (1).
        self::assertSame(['3', '1'], $keys($this->builder->buildShiftBucketDistribution($result)));
    }

    public function testShareDistributionKeepsBucketsWithoutALabelAfterTheDefinedOnes(): void
    {
        $result = new BenchmarkAggregationResult(
            BenchmarkSideCounts::empty(),
            BenchmarkSideCounts::empty(),
            [
                new BenchmarkDistributionRow('urgency', '9', null, 1, 10),
                new BenchmarkDistributionRow('urgency', '2', null, 30, 300),
                new BenchmarkDistributionRow('urgency', '8', null, 1, 10),
                new BenchmarkDistributionRow('urgency', '1', null, 40, 400),
            ],
        );

        $buckets = $this->builder->buildUrgencyDistribution($result)->buckets;

        self::assertSame(['1', '2', '9', '8'], array_map(static fn (\App\Statistics\Benchmarking\Application\DTO\BenchmarkDistributionBucket $bucket): string => $bucket->key, $buckets));
    }

    public function testMetricByKeyReturnsMatchingMetric(): void
    {
        $result = new BenchmarkAggregationResult(
            new BenchmarkSideCounts(
                200, 120, 40, 20, 10, 8, 6, 0, 0, 4, 80, 60, 60,
                50, 40, 30, 100, 80, 0, 65.0, 45.0, 46.0,
            ),
            BenchmarkSideCounts::empty(),
            [],
        );

        $metrics = $this->builder->buildKpiMetrics($result);

        self::assertSame(BenchmarkMetricKey::WithPhysician, $this->builder->metricByKey($metrics, BenchmarkMetricKey::WithPhysician)?->key);
        self::assertNull($this->builder->metricByKey($metrics, BenchmarkMetricKey::IndicationMix));
    }

    public function testKpiMetricsUseMeanTransportNotMedian(): void
    {
        $result = new BenchmarkAggregationResult(
            new BenchmarkSideCounts(
                200, 120, 40, 20, 10, 8, 6, 0, 0, 4, 80, 60, 60,
                50, 40, 30, 100, 80, 0, 65.0, 20.0, 20.4,
            ),
            new BenchmarkSideCounts(
                1000, 400, 100, 50, 40, 30, 20, 0, 0, 10, 300, 400, 300,
                200, 180, 120, 520, 420, 0, 60.0, 19.0, 21.1,
            ),
            [],
        );

        $metrics = $this->builder->buildKpiMetrics($result);
        $mean = $this->findMetric($metrics, BenchmarkMetricKey::MeanTransport);
        $median = $this->findMetric($metrics, BenchmarkMetricKey::MedianTransport);

        self::assertNotNull($mean);
        self::assertNull($median);
        self::assertSame(20.4, $mean->primaryValue);
        self::assertSame(21.1, $mean->comparisonValue);
    }

    /**
     * @param list<\App\Statistics\Benchmarking\Application\DTO\BenchmarkMetric> $metrics
     */
    private function findMetric(array $metrics, BenchmarkMetricKey $key): ?\App\Statistics\Benchmarking\Application\DTO\BenchmarkMetric
    {
        foreach ($metrics as $metric) {
            if ($metric->key === $key) {
                return $metric;
            }
        }

        return null;
    }
}
