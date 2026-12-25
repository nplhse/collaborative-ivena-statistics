<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\Application\IndicationDashboard;

use App\Allocation\Application\DTO\MyHospitals\CoveredPeriod;
use App\Allocation\Application\DTO\MyHospitals\HospitalDataSnapshot;
use App\Statistics\Application\CellSuppression\CellSuppressionContext;
use App\Statistics\Application\CellSuppression\CellSuppressionLabel;
use App\Statistics\Application\DTO\StatisticsPeriodBounds;
use App\Statistics\Application\IndicationDashboard\IndicationDashboardAssembler;
use App\Statistics\Application\Mapping\AllocationStatsDayTimeBucketProjectionCode;
use App\Statistics\Application\TimeSeries\TimeSeriesDataLevelMap;
use App\Statistics\Application\TimeSeries\TimeSeriesGrain;
use App\Statistics\Infrastructure\Query\IndicationDashboard\Dto\IndicationDashboardMetricsRow;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Translation\IdentityTranslator;

final class IndicationDashboardAssemblerTest extends TestCase
{
    private IndicationDashboardAssembler $assembler;

    protected function setUp(): void
    {
        $this->assembler = new IndicationDashboardAssembler(new IdentityTranslator(), new MockClock('2026-05-15 10:00:00'), new CellSuppressionLabel(new IdentityTranslator()));
    }

    public function testBuildGenderSegments(): void
    {
        $segments = $this->assembler->buildGenderSegments(
            ['male' => 60, 'female' => 40, 'other' => 0, 'unknown' => 5],
            100,
        );

        self::assertCount(3, $segments);
        self::assertSame(60.0, $segments[0]->percent);
        self::assertSame('bg-gender-male', $segments[0]->barClass);
    }

    public function testBuildUrgencySegments(): void
    {
        $metrics = new IndicationDashboardMetricsRow(
            totalIndication: 100,
            totalBaseline: 0,
            withPhysicianIndication: 0,
            withPhysicianBaseline: 0,
            resusIndication: 0,
            resusBaseline: 0,
            cathlabIndication: 0,
            cathlabBaseline: 0,
            urgencyEmergencyIndication: 10,
            urgencyEmergencyBaseline: 0,
            infectiousIndication: 0,
            infectiousBaseline: 0,
            cprIndication: 0,
            cprBaseline: 0,
            ventilatedIndication: 0,
            ventilatedBaseline: 0,
            shockIndication: 0,
            shockBaseline: 0,
            pregnantIndication: 0,
            pregnantBaseline: 0,
            workAccidentIndication: 0,
            workAccidentBaseline: 0,
            nightDaytimeIndication: 0,
            nightDaytimeBaseline: 0,
            weekendIndication: 0,
            weekendBaseline: 0,
            age80PlusIndication: 0,
            age80PlusBaseline: 0,
            maleIndication: 0,
            maleBaseline: 0,
            femaleIndication: 0,
            femaleBaseline: 0,
            medianAgeIndication: null,
            medianAgeBaseline: null,
            meanTransportMinutesIndication: null,
            meanTransportMinutesBaseline: null,
            groundTransportIndication: 0,
            groundTransportBaseline: 0,
            airTransportIndication: 0,
            airTransportBaseline: 0,
            urgencyInpatientIndication: 70,
            urgencyInpatientBaseline: 0,
            urgencyOutpatientIndication: 20,
            urgencyOutpatientBaseline: 0,
        );

        $segments = $this->assembler->buildUrgencySegments($metrics);

        self::assertCount(3, $segments);
        self::assertSame(70.0, $segments[1]->percent);
        self::assertSame('bg-urgency-2', $segments[1]->barClass);
    }

    public function testBuildTransportTimeDistribution(): void
    {
        $rows = $this->assembler->buildTransportTimeDistribution(
            [
                'under_10' => 5,
                '10_20' => 10,
                '20_30' => 15,
                'unknown' => 99,
            ],
            30,
        );

        self::assertCount(7, $rows);
        self::assertSame('statistics.distribution.transport_time_bucket.under_10', $rows[0]->labelTranslationKey);
        self::assertSame(5, $rows[0]->count);
        // #2998: the share stays unrounded; the formatter rounds it.
        self::assertSame(16.7, round($rows[0]->percent, 1));
        self::assertSame('statistics.distribution.transport_time_bucket.over_60', $rows[6]->labelTranslationKey);
        self::assertSame(0, $rows[6]->count);
    }

    public function testBuildSummaryDeckAndTimeSeries(): void
    {
        $metrics = $this->sampleMetrics();
        $deck = $this->assembler->buildSummaryDeck(
            ['male' => 60, 'female' => 30, 'other' => 5, 'unknown' => 5],
            $metrics,
        );
        $series = $this->assembler->buildTimeSeries([
            ['year' => 2026, 'month' => 3, 'count' => 12],
            ['year' => 2026, 'month' => 4, 'count' => 8],
        ]);

        self::assertSame(100, $deck->caseCount);
        self::assertCount(3, $deck->genderSegments);
        self::assertCount(3, $deck->urgencySegments);
        self::assertSame(['2026-03', '2026-04'], $series->labels);
        self::assertSame([12, 8], $series->values);

        $daily = $this->assembler->buildTimeSeries(
            [
                ['year' => 2026, 'month' => 9, 'day' => 1, 'count' => 12],
                ['year' => 2026, 'month' => 9, 'day' => 3, 'count' => 17],
            ],
            TimeSeriesGrain::Day,
            new StatisticsPeriodBounds(
                new \DateTimeImmutable('2026-09-01 00:00:00'),
                new \DateTimeImmutable('2026-10-01 00:00:00'),
            ),
            new \DateTimeImmutable('2026-09-03 12:00:00'),
        );
        self::assertSame(['2026-09-01', '2026-09-02', '2026-09-03'], $daily->labels);
        self::assertSame([12, 0, 17], $daily->values);
    }

    public function testTimeSeriesIsClippedAtTheClockWhenNoReferenceTimeIsGiven(): void
    {
        $assembler = new IndicationDashboardAssembler(
            new IdentityTranslator(),
            new MockClock(new \DateTimeImmutable('2027-06-15 12:00:00')),
            new CellSuppressionLabel(new IdentityTranslator()),
        );

        $series = $assembler->buildTimeSeries(
            [['year' => 2027, 'month' => 1, 'count' => 5]],
            TimeSeriesGrain::Month,
            new StatisticsPeriodBounds(
                new \DateTimeImmutable('2027-01-01 00:00:00'),
                new \DateTimeImmutable('2028-01-01 00:00:00'),
            ),
        );

        self::assertSame(['2027-01', '2027-02', '2027-03', '2027-04', '2027-05'], $series->labels);
        self::assertSame([5, 0, 0, 0, 0], $series->values);
    }

    public function testBuildAgeHistogramAndGroupDistribution(): void
    {
        $histogram = $this->assembler->buildAgeHistogram([
            ['age' => 40, 'count' => 3],
            ['age' => 55, 'count' => 7],
        ]);
        $groups = $this->assembler->buildAgeGroupDistribution(['50_59' => 4, '80_89' => 1]);

        self::assertSame(['40', '55'], $histogram->labels);
        self::assertSame(80.0, $groups[4]->percent);
        self::assertSame(20.0, $groups[7]->percent);
        self::assertSame(0.0, $groups[0]->percent);
    }

    public function testAgeGroupSharesLeaveOutCasesWithoutAge(): void
    {
        // #1795: 10 cases, 1 without age (not in the age buckets); 3 of the 9 with an age are 80–89 → 33.3 %.
        $groups = $this->assembler->buildAgeGroupDistribution(['50_59' => 6, '80_89' => 3, 'unknown' => 1]);

        self::assertSame([33.3, 66.7], [round($groups[7]->percent, 1), round($groups[4]->percent, 1)]);
    }

    public function testBuildDistributionSections(): void
    {
        $metrics = $this->sampleMetrics();
        $gender = $this->assembler->buildGenderDistribution(
            ['male' => 50, 'female' => 40, 'other' => 5, 'unknown' => 5],
            100,
        );
        $urgency = $this->assembler->buildUrgencyDistribution($metrics);
        $transport = $this->assembler->buildTransportDistribution($metrics);
        $resources = $this->assembler->buildResourcesDistribution($metrics);
        $clinical = $this->assembler->buildClinicalFeatures($metrics);

        self::assertCount(4, $gender);
        self::assertSame(50.0, $gender[0]->percent);
        self::assertCount(3, $urgency);
        self::assertSame(20.0, $transport[1]->percent);
        self::assertSame(5, $resources[0]->count);
        self::assertSame(3, $clinical[0]->count);
    }

    public function testBuildHeatmaps(): void
    {
        $dayTime = $this->assembler->buildDayTimeHeatmap([
            ['weekday' => 1, 'dayTimeBucketCode' => 2, 'count' => 4],
        ]);
        $shift = $this->assembler->buildShiftHeatmap([
            ['weekday' => 7, 'shiftBucketCode' => 1, 'count' => 9],
        ]);

        self::assertSame(4, $dayTime->maxCount);
        self::assertSame(4, $dayTime->matrix[0][0]);
        self::assertSame(9, $shift->maxCount);
        self::assertSame(9, $shift->matrix[6][2]);
        self::assertContains('stats.indication.weekday.1', $dayTime->rowLabels);
    }

    private function sampleMetrics(): IndicationDashboardMetricsRow
    {
        return new IndicationDashboardMetricsRow(
            totalIndication: 100,
            totalBaseline: 0,
            withPhysicianIndication: 3,
            withPhysicianBaseline: 0,
            resusIndication: 5,
            resusBaseline: 0,
            cathlabIndication: 2,
            cathlabBaseline: 0,
            urgencyEmergencyIndication: 10,
            urgencyEmergencyBaseline: 0,
            infectiousIndication: 1,
            infectiousBaseline: 0,
            cprIndication: 2,
            cprBaseline: 0,
            ventilatedIndication: 3,
            ventilatedBaseline: 0,
            shockIndication: 1,
            shockBaseline: 0,
            pregnantIndication: 0,
            pregnantBaseline: 0,
            workAccidentIndication: 0,
            workAccidentBaseline: 0,
            nightDaytimeIndication: 0,
            nightDaytimeBaseline: 0,
            weekendIndication: 0,
            weekendBaseline: 0,
            age80PlusIndication: 0,
            age80PlusBaseline: 0,
            maleIndication: 0,
            maleBaseline: 0,
            femaleIndication: 0,
            femaleBaseline: 0,
            medianAgeIndication: null,
            medianAgeBaseline: null,
            meanTransportMinutesIndication: null,
            meanTransportMinutesBaseline: null,
            groundTransportIndication: 80,
            groundTransportBaseline: 0,
            airTransportIndication: 20,
            airTransportBaseline: 0,
            urgencyInpatientIndication: 70,
            urgencyInpatientBaseline: 0,
            urgencyOutpatientIndication: 20,
            urgencyOutpatientBaseline: 0,
        );
    }

    /**
     * #1858: hospitals 1–3 are foreign, 9 is the viewer's own. Age groups 40 + 30 + 6 (+ 0): the 6 is too small and
     * the smallest shown group (30) is hidden as well, because the groups add up to the shown total.
     */
    public function testHiddenAgeGroupsLoseCountAndShareAndGetAComplement(): void
    {
        $cells = new CellSuppressionContext([9], [
            'age_group.18_29' => [1, 2, 3],
            'age_group.30_39' => [1, 2, 3],
            'age_group.40_49' => [1, 2, 3],
        ]);

        $rows = $this->assembler->buildAgeGroupDistribution(['18_29' => 40, '30_39' => 30, '40_49' => 6], $cells);
        $byLabel = [];
        foreach ($rows as $row) {
            $byLabel[$row->labelTranslationKey] = [$row->count, $row->suppressionLabel];
        }

        self::assertSame([40, null], $byLabel['stats.indication.age_group.18_29']);
        self::assertSame([0, 'stats.cell_suppression.complementary'], $byLabel['stats.indication.age_group.30_39']);
        self::assertSame([0, 'stats.cell_suppression.cases'], $byLabel['stats.indication.age_group.40_49']);
    }

    public function testTimeSeriesHidesSmallPointsAsGaps(): void
    {
        $cells = new CellSuppressionContext([9], [
            'time_series.2026-01' => [1, 2, 3],
            'time_series.2026-02' => [1, 2],
            'time_series.2026-03' => [1, 2, 3],
            'time_series.2026-04' => [9],
        ]);

        $series = $this->assembler->buildTimeSeries([
            ['year' => 2026, 'month' => 1, 'count' => 50],
            ['year' => 2026, 'month' => 2, 'count' => 40],
            ['year' => 2026, 'month' => 3, 'count' => 20],
            ['year' => 2026, 'month' => 4, 'count' => 3],
        ], cells: $cells);

        // February has only 2 hospitals; March (20) is the smallest shown foreign point; April is the viewer's own.
        self::assertSame([50, null, null, 3], $series->values);
        self::assertSame([null, 'stats.cell_suppression.hospitals', 'stats.cell_suppression.complementary', null], $series->suppressedLabels);
    }

    public function testTimeSeriesLeavesAMonthWithoutDataAsAGap(): void
    {
        // Imports cover January to April 2026 except March; February has no allocation but is covered. With 600
        // allocations in 120 days (5 a day), the 31 days of March are a gap.
        $levels = TimeSeriesDataLevelMap::fromSnapshots(TimeSeriesGrain::Month, [
            new HospitalDataSnapshot(1, 600, null, null, ['2026-01' => 10, '2026-04' => 5], [
                new CoveredPeriod(new \DateTimeImmutable('2026-01-01'), new \DateTimeImmutable('2026-02-28')),
                new CoveredPeriod(new \DateTimeImmutable('2026-04-01'), new \DateTimeImmutable('2026-04-30')),
            ], 2, 0, 0, 0, 0, null, [], []),
        ], true);

        $series = $this->assembler->buildTimeSeries(
            [['year' => 2026, 'month' => 1, 'count' => 10], ['year' => 2026, 'month' => 4, 'count' => 5]],
            TimeSeriesGrain::Month,
            new StatisticsPeriodBounds(new \DateTimeImmutable('2026-01-01'), new \DateTimeImmutable('2026-05-01')),
            levels: $levels,
        );

        self::assertSame([10, 0, null, 5], $series->values);
        self::assertSame(['complete', 'complete', 'missing', 'complete'], $series->levels);
    }

    public function testTimeSeriesKeepsAGapOutOfTheSmallCellPartition(): void
    {
        $levels = TimeSeriesDataLevelMap::fromSnapshots(TimeSeriesGrain::Month, [
            new HospitalDataSnapshot(1, 90, null, null, ['2026-01' => 50, '2026-02' => 40], [
                new CoveredPeriod(new \DateTimeImmutable('2026-01-01'), new \DateTimeImmutable('2026-02-28')),
            ], 1, 0, 0, 0, 0, null, [], []),
        ], false);
        $cells = new CellSuppressionContext([9], [
            'time_series.2026-01' => [1, 2, 3],
            'time_series.2026-02' => [1, 2, 3],
        ]);

        $series = $this->assembler->buildTimeSeries(
            [['year' => 2026, 'month' => 1, 'count' => 50], ['year' => 2026, 'month' => 2, 'count' => 40]],
            TimeSeriesGrain::Month,
            new StatisticsPeriodBounds(new \DateTimeImmutable('2026-01-01'), new \DateTimeImmutable('2026-04-01')),
            cells: $cells,
            levels: $levels,
        );

        // March has no data: a gap, not a cell, so no shown point is hidden as its complement.
        self::assertSame([50, 40, null], $series->values);
        self::assertSame([null, null, null], $series->suppressedLabels);
        self::assertSame(['complete', 'complete', 'missing'], $series->levels);
    }

    public function testHeatmapHidesSmallCellsAndLeavesThemOutOfTheMaximum(): void
    {
        $cells = new CellSuppressionContext([9], [
            'day_time.1.1' => [1, 2, 3],
            'day_time.2.1' => [1, 2, 3],
            'day_time.3.1' => [1, 2, 3],
        ]);

        $heatmap = $this->assembler->buildDayTimeHeatmap([
            ['weekday' => 1, 'dayTimeBucketCode' => 1, 'count' => 30],
            ['weekday' => 2, 'dayTimeBucketCode' => 1, 'count' => 12],
            ['weekday' => 3, 'dayTimeBucketCode' => 1, 'count' => 4],
        ], $cells);

        $column = array_search(1, array_map(
            static fn (AllocationStatsDayTimeBucketProjectionCode $code): int => $code->value,
            AllocationStatsDayTimeBucketProjectionCode::displayOrder(),
        ), true);
        self::assertIsInt($column);
        self::assertSame([30, null, null], [$heatmap->matrix[0][$column], $heatmap->matrix[1][$column], $heatmap->matrix[2][$column]]);
        self::assertSame('stats.cell_suppression.cases', $heatmap->suppressedLabels[2][$column]);
        self::assertSame(30, $heatmap->maxCount);
    }

    public function testWithoutAnActiveContextNothingIsHidden(): void
    {
        $rows = $this->assembler->buildAgeGroupDistribution(['0_17' => 3], CellSuppressionContext::none());

        self::assertSame([3, null], [$rows[0]->count, $rows[0]->suppressionLabel]);
    }
}
