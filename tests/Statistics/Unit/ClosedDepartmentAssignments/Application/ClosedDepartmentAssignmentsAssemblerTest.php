<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\ClosedDepartmentAssignments\Application;

use App\Allocation\Application\DTO\MyHospitals\CoveredPeriod;
use App\Allocation\Application\DTO\MyHospitals\HospitalDataSnapshot;
use App\Statistics\Application\CellSuppression\CellSuppressionContext;
use App\Statistics\Application\CellSuppression\CellSuppressionLabel;
use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\Application\DTO\StatisticsFilterPeriod;
use App\Statistics\Application\DTO\StatisticsFilterScope;
use App\Statistics\Application\DTO\StatisticsPeriodBounds;
use App\Statistics\Application\DTO\StatisticsScopeCriteria;
use App\Statistics\Application\TimeSeries\TimeSeriesDataLevelMap;
use App\Statistics\Application\TimeSeries\TimeSeriesGrain;
use App\Statistics\ClosedDepartmentAssignments\Application\ClosedDepartmentAssignmentsAssembler;
use App\Statistics\ClosedDepartmentAssignments\Application\ClosedDepartmentExploreUrlFactory;
use App\Statistics\ClosedDepartmentAssignments\Application\DTO\ClosedDepartmentAssignmentsCriteria;
use App\Statistics\ClosedDepartmentAssignments\Application\DTO\ClosedDepartmentDistributionRow;
use App\Statistics\ClosedDepartmentAssignments\Application\DTO\ClosedDepartmentNamedRow;
use App\Statistics\ClosedDepartmentAssignments\Infrastructure\Query\Dto\ClosedDepartmentMetricsRow;
use App\Statistics\ClosedDepartmentAssignments\Infrastructure\Query\Dto\ClosedDepartmentSliceData;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Translation\IdentityTranslator;

final class ClosedDepartmentAssignmentsAssemblerTest extends TestCase
{
    public function testKpisHideShareWhenTotalIsZero(): void
    {
        $assembler = $this->assembler();
        $kpis = $assembler->kpis(ClosedDepartmentMetricsRow::empty());

        self::assertSame(0, $kpis->closedCount);
        self::assertSame(0, $kpis->departmentCount);
        self::assertSame(0, $kpis->totalDepartmentCount);
        self::assertNull($kpis->sharePercent);
        self::assertNull($kpis->meanTransportMinutes);
    }

    public function testDistributionRowsIncludePercentagePointDeltasVersusRegular(): void
    {
        $metrics = new ClosedDepartmentMetricsRow(
            totalCount: 100,
            closedCount: 20,
            regularCount: 80,
            closedDepartmentCount: 2,
            totalDepartmentCount: 5,
            closedSk1: 10,
            regularSk1: 8,
            closedSk2: 6,
            regularSk2: 40,
            closedSk3: 4,
            regularSk3: 32,
            closedMale: 12,
            regularMale: 24,
            closedFemale: 8,
            regularFemale: 56,
            closedOther: 0,
            regularOther: 0,
            closedWithPhysician: 8,
            regularWithPhysician: 8,
            closedResus: 4,
            regularResus: 4,
            closedCathlab: 0,
            regularCathlab: 0,
            closedCpr: 0,
            regularCpr: 0,
            closedVentilated: 0,
            regularVentilated: 0,
            closedShock: 0,
            regularShock: 0,
            closedPregnant: 0,
            regularPregnant: 0,
            closedMeanTransportMinutes: 22.0,
            regularMeanTransportMinutes: 16.0,
        );
        $assembler = $this->assembler();
        $criteria = $this->criteria();

        $gender = $assembler->gender($metrics);
        self::assertCount(2, $gender);
        self::assertSame(60.0, $gender[0]->percent);
        self::assertSame(30.0, $gender[0]->regularPercent);
        self::assertSame(30.0, $gender[0]->deltaPp);

        $urgency = $assembler->urgency($metrics, $criteria);
        self::assertCount(3, $urgency);
        self::assertSame(50.0, $urgency[0]->percent);
        self::assertSame(10.0, $urgency[0]->regularPercent);
        self::assertSame(40.0, $urgency[0]->deltaPp);

        $resources = $assembler->resources($metrics, $criteria);
        self::assertSame(20.0, $resources[0]->percent);
        self::assertSame(5.0, $resources[0]->regularPercent);
        self::assertSame(15.0, $resources[0]->deltaPp);
        self::assertSame(0.0, $resources[1]->percent);
        self::assertSame(0.0, $resources[1]->regularPercent);
        self::assertSame(0.0, $resources[1]->deltaPp);

        $clinical = $assembler->clinicalFeatures($metrics, $criteria);
        self::assertSame(40.0, $clinical[0]->percent);
        self::assertSame(10.0, $clinical[0]->regularPercent);
        self::assertSame(30.0, $clinical[0]->deltaPp);
        self::assertSame(0.0, $clinical[4]->percent);
        self::assertSame(0.0, $clinical[4]->deltaPp);
    }

    public function testHeatmapUsesTwelveTwoHourSlots(): void
    {
        $slice = new ClosedDepartmentSliceData(
            [],
            [],
            [],
            [],
            [],
            [],
            [],
            [],
            [],
            [],
            [
                ['weekday' => 1, 'twoHourSlot' => 0, 'count' => 5],
                ['weekday' => 1, 'twoHourSlot' => 1, 'count' => 1],
            ],
        );

        $heatmap = $this->assembler()->weekdayDayTimeHeatmap($slice);

        self::assertCount(12, $heatmap->columnLabels);
        self::assertCount(7, $heatmap->rowLabels);
        self::assertSame('00–02', $heatmap->columnLabels[0]);
        self::assertSame('22–24', $heatmap->columnLabels[11]);
        self::assertSame(5, $heatmap->matrix[0][0]);
        self::assertSame(1, $heatmap->matrix[0][1]);
        self::assertSame(5, $heatmap->maxCount);
    }

    public function testNamedRowsUseShareOfClosedAndExploreKey(): void
    {
        $rows = $this->assembler()->namedRows(
            [
                ['id' => 7, 'name' => 'Innere', 'closed' => 4, 'total' => 8],
            ],
            10,
            $this->criteria(),
            'speciality',
        );

        self::assertCount(1, $rows);
        self::assertSame('Innere', $rows[0]->name);
        self::assertSame(4, $rows[0]->closedCount);
        self::assertSame(40.0, $rows[0]->shareOfClosed);
        self::assertSame('/explore/allocation', $rows[0]->exploreUrl);
    }

    /**
     * A row without an entity id is the unknown value: it gets the unknown label, and only the occasion list can
     * filter for it ("occasion=none"); other lists link without an id.
     */
    public function testUnknownRowsLinkToMissingOccasionsOnly(): void
    {
        $router = $this->createStub(UrlGeneratorInterface::class);
        $router->method('generate')->willReturnCallback(
            static fn (string $route, array $params): string => '/explore/allocation?'.http_build_query(array_intersect_key($params, ['occasion' => true, 'speciality' => true])),
        );
        $assembler = new ClosedDepartmentAssignmentsAssembler(
            new IdentityTranslator(),
            new ClosedDepartmentExploreUrlFactory($router),
            new MockClock('2026-05-15 10:00:00'),
            new CellSuppressionLabel(new IdentityTranslator()),
        );
        $rows = [
            ['id' => 3, 'name' => 'Sturz', 'closed' => 2, 'total' => 2],
            ['id' => null, 'name' => '', 'closed' => 1, 'total' => 1],
        ];

        $occasions = $assembler->namedRows($rows, 3, $this->criteria(), 'occasion');
        $specialities = $assembler->namedRows($rows, 3, $this->criteria(), 'speciality');

        self::assertSame(
            [['Sturz', '/explore/allocation?occasion=3'], ['stats.closed_department.label.unknown', '/explore/allocation?occasion=none']],
            array_map(static fn (ClosedDepartmentNamedRow $row): array => [$row->name, $row->exploreUrl], $occasions),
        );
        self::assertSame(
            [['Sturz', '/explore/allocation?speciality=3'], ['stats.closed_department.label.unknown', '/explore/allocation?']],
            array_map(static fn (ClosedDepartmentNamedRow $row): array => [$row->name, $row->exploreUrl], $specialities),
        );
    }

    /**
     * #1858: a complete list of 30 closed cases: Innere 20 (hospitals 1–3), Chirurgie 6 (too few), Neuro 4 (one
     * hospital). Two rows are hidden, so no complement is needed; hospital 9 is the viewer's own.
     */
    public function testNamedRowsHideSmallCellsForRestrictedViewers(): void
    {
        $rows = $this->assembler()->namedRows(
            [
                ['id' => 7, 'name' => 'Innere', 'closed' => 20, 'total' => 40],
                ['id' => 8, 'name' => 'Chirurgie', 'closed' => 6, 'total' => 12],
                ['id' => 9, 'name' => 'Neuro', 'closed' => 4, 'total' => 9],
            ],
            30,
            $this->criteria(),
            'speciality',
            cells: new CellSuppressionContext([9], ['speciality.7' => [1, 2, 3], 'speciality.8' => [1, 2, 3], 'speciality.9' => [1]]),
            cellKind: 'speciality',
            complete: true,
        );

        self::assertSame(
            [[20, null], [0, 'stats.cell_suppression.cases'], [0, 'stats.cell_suppression.hospitals']],
            array_map(static fn (ClosedDepartmentNamedRow $row): array => [$row->closedCount, $row->suppressionLabel], $rows),
        );
        self::assertNull($rows[1]->shareOfClosed);
    }

    public function testTransportKeepsUnknownBucketAndNullMedian(): void
    {
        $metrics = new ClosedDepartmentMetricsRow(
            totalCount: 4,
            closedCount: 4,
            regularCount: 0,
            closedDepartmentCount: 1,
            totalDepartmentCount: 1,
            closedSk1: 4,
            regularSk1: 0,
            closedSk2: 0,
            regularSk2: 0,
            closedSk3: 0,
            regularSk3: 0,
            closedMale: 4,
            regularMale: 0,
            closedFemale: 0,
            regularFemale: 0,
            closedOther: 0,
            regularOther: 0,
            closedWithPhysician: 0,
            regularWithPhysician: 0,
            closedResus: 0,
            regularResus: 0,
            closedCathlab: 0,
            regularCathlab: 0,
            closedCpr: 0,
            regularCpr: 0,
            closedVentilated: 0,
            regularVentilated: 0,
            closedShock: 0,
            regularShock: 0,
            closedPregnant: 0,
            regularPregnant: 0,
            closedMeanTransportMinutes: null,
            regularMeanTransportMinutes: null,
        );
        $slice = new ClosedDepartmentSliceData(
            [],
            [],
            [],
            [],
            [],
            [],
            [],
            [],
            ['unknown' => 2, 'under_10' => 2],
            [],
            [],
        );

        $transport = $this->assembler()->transport($metrics, $slice);

        self::assertNull($transport->closedMeanMinutes);
        $unknown = array_find($transport->closedBuckets, fn ($bucket): bool => 'statistics.distribution.transport_time_bucket.unknown' === $bucket->labelTranslationKey);

        self::assertNotNull($unknown);
        self::assertSame(2, $unknown->count);
        self::assertSame(50.0, $unknown->percent);
        self::assertCount(count($transport->closedBuckets), $transport->totalBuckets);
        self::assertSame(2, array_last($transport->totalBuckets)->count);
        self::assertSame(50.0, array_last($transport->totalBuckets)->percent);
    }

    public function testGenderAndUrgencyUseOverviewBarClasses(): void
    {
        $metrics = new ClosedDepartmentMetricsRow(
            totalCount: 10,
            closedCount: 10,
            regularCount: 0,
            closedDepartmentCount: 1,
            totalDepartmentCount: 1,
            closedSk1: 5,
            regularSk1: 0,
            closedSk2: 3,
            regularSk2: 0,
            closedSk3: 2,
            regularSk3: 0,
            closedMale: 6,
            regularMale: 0,
            closedFemale: 4,
            regularFemale: 0,
            closedOther: 0,
            regularOther: 0,
            closedWithPhysician: 0,
            regularWithPhysician: 0,
            closedResus: 0,
            regularResus: 0,
            closedCathlab: 0,
            regularCathlab: 0,
            closedCpr: 0,
            regularCpr: 0,
            closedVentilated: 0,
            regularVentilated: 0,
            closedShock: 0,
            regularShock: 0,
            closedPregnant: 0,
            regularPregnant: 0,
            closedMeanTransportMinutes: 21.0,
            regularMeanTransportMinutes: null,
        );

        $gender = $this->assembler()->gender($metrics);
        self::assertSame('bg-gender-male', $gender[0]->barClass);
        self::assertSame(6, $gender[0]->count);
        self::assertSame(60.0, $gender[0]->percent);
        self::assertSame('bg-gender-female', $gender[1]->barClass);
        self::assertSame(40.0, $gender[1]->percent);

        $urgency = $this->assembler()->urgency($metrics, $this->criteria());
        self::assertSame('bg-urgency-1', $urgency[0]->barClass);
        self::assertSame(50.0, $urgency[0]->percent);
        self::assertSame('bg-urgency-2', $urgency[1]->barClass);
        self::assertSame('bg-urgency-3', $urgency[2]->barClass);

        $kpis = $this->assembler()->kpis($metrics);
        self::assertSame(21.0, $kpis->meanTransportMinutes);
    }

    public function testResourcesAndClinicalFeaturesAreSplitAndAlwaysShown(): void
    {
        $metrics = new ClosedDepartmentMetricsRow(
            totalCount: 10,
            closedCount: 10,
            regularCount: 0,
            closedDepartmentCount: 1,
            totalDepartmentCount: 1,
            closedSk1: 10,
            regularSk1: 0,
            closedSk2: 0,
            regularSk2: 0,
            closedSk3: 0,
            regularSk3: 0,
            closedMale: 10,
            regularMale: 0,
            closedFemale: 0,
            regularFemale: 0,
            closedOther: 0,
            regularOther: 0,
            closedWithPhysician: 4,
            regularWithPhysician: 0,
            closedResus: 3,
            regularResus: 0,
            closedCathlab: 0,
            regularCathlab: 0,
            closedCpr: 0,
            regularCpr: 0,
            closedVentilated: 1,
            regularVentilated: 0,
            closedShock: 0,
            regularShock: 0,
            closedPregnant: 0,
            regularPregnant: 0,
            closedMeanTransportMinutes: 21.0,
            regularMeanTransportMinutes: null,
        );
        $assembler = $this->assembler();
        $criteria = $this->criteria();

        $resources = $assembler->resources($metrics, $criteria);
        self::assertCount(2, $resources);
        self::assertSame('statistics.distribution.dim.requires_resus', $resources[0]->labelTranslationKey);
        self::assertSame(3, $resources[0]->count);
        self::assertSame(30.0, $resources[0]->percent);
        self::assertSame('statistics.distribution.dim.requires_cathlab', $resources[1]->labelTranslationKey);
        self::assertSame(0, $resources[1]->count);
        self::assertSame(0.0, $resources[1]->percent);

        $clinical = $assembler->clinicalFeatures($metrics, $criteria);
        self::assertCount(5, $clinical);
        self::assertSame('statistics.distribution.dim.is_with_physician', $clinical[0]->labelTranslationKey);
        self::assertSame(4, $clinical[0]->count);
        self::assertSame(40.0, $clinical[0]->percent);
        self::assertSame('statistics.distribution.dim.is_ventilated', $clinical[2]->labelTranslationKey);
        self::assertSame(1, $clinical[2]->count);
        self::assertSame('stats.analysis.feature.is_pregnant', $clinical[4]->labelTranslationKey);
        self::assertSame(0, $clinical[4]->count);
    }

    /**
     * #2869: 30 closed assignments from hospitals 1 to 3, but only 8 with a valid transport time, so the mean is hidden
     * with the values text. The count itself passes and stays.
     */
    public function testKpisHideTheMeanTransportFromTooFewValues(): void
    {
        $metrics = ClosedDepartmentMetricsRow::fromKpis(60, 30, 2, 5, 18.4, closedTransportValid: 8);
        $hospitals = ['total' => [1, 2, 3], 'closed' => [1, 2, 3], 'closed.transport_valid' => [1, 2, 3]];

        $kpis = $this->assembler()->kpis($metrics, new CellSuppressionContext([9], $hospitals));

        self::assertSame(30, $kpis->closedCount);
        self::assertNull($kpis->meanTransportMinutes);
        self::assertSame('stats.cell_suppression.observations.cases', $kpis->meanTransportSuppressionLabel);
        self::assertNull($kpis->meanTransportObservations);
    }

    public function testKpisShowTheMeanTransportWithItsNumberOfValues(): void
    {
        $metrics = ClosedDepartmentMetricsRow::fromKpis(60, 30, 2, 5, 18.4, closedTransportValid: 12);
        $hospitals = ['total' => [1, 2, 3], 'closed' => [1, 2, 3], 'closed.transport_valid' => [1, 2, 3]];

        $kpis = $this->assembler()->kpis($metrics, new CellSuppressionContext([9], $hospitals));

        self::assertSame(18.4, $kpis->meanTransportMinutes);
        self::assertNull($kpis->meanTransportSuppressionLabel);
        self::assertSame(12, $kpis->meanTransportObservations);
    }

    /**
     * #2869: the closed side has 12 valid transport times from hospitals 1 and 2 only, so its mean is hidden for its
     * hospitals and the difference is left out; the regular side has 40 values from 3 hospitals and keeps its mean.
     */
    public function testTransportHidesTheMeanOfASideWithTooFewHospitals(): void
    {
        $metrics = $this->transportMetrics(closedCount: 20, regularCount: 50, closedValid: 12, regularValid: 40);
        $hospitals = [
            'closed' => [1, 2, 3],
            'regular' => [1, 2, 3],
            'closed.transport_valid' => [1, 2],
            'regular.transport_valid' => [1, 2, 3],
        ];

        $transport = $this->assembler()->transport($metrics, $this->emptySlice(), new CellSuppressionContext([9], $hospitals));

        self::assertNull($transport->closedMeanMinutes);
        self::assertSame('stats.cell_suppression.observations.hospitals', $transport->closedMeanSuppressionLabel);
        self::assertSame(15.0, $transport->regularMeanMinutes);
        self::assertSame(40, $transport->regularMeanObservations);
        self::assertNull($transport->meanDeltaMinutes);
    }

    public function testTransportKeepsTheCountTextWhenTheSideCountIsHidden(): void
    {
        $metrics = $this->transportMetrics(closedCount: 6, regularCount: 50, closedValid: 6, regularValid: 40);
        $hospitals = [
            'closed' => [1, 2, 3],
            'regular' => [1, 2, 3],
            'closed.transport_valid' => [1, 2, 3],
            'regular.transport_valid' => [1, 2, 3],
        ];

        $transport = $this->assembler()->transport($metrics, $this->emptySlice(), new CellSuppressionContext([9], $hospitals));

        self::assertNull($transport->closedMeanMinutes);
        self::assertSame('stats.cell_suppression.cases', $transport->closedMeanSuppressionLabel);
    }

    public function testTransportShowsBothMeansAndTheirDifferenceWithoutTheRule(): void
    {
        $metrics = $this->transportMetrics(closedCount: 6, regularCount: 50, closedValid: 4, regularValid: 40);

        $transport = $this->assembler()->transport($metrics, $this->emptySlice());

        self::assertSame(20.0, $transport->closedMeanMinutes);
        self::assertSame(15.0, $transport->regularMeanMinutes);
        self::assertSame(5.0, $transport->meanDeltaMinutes);
        self::assertSame(4, $transport->closedMeanObservations);
        self::assertNull($transport->closedMeanSuppressionLabel);
    }

    /**
     * #2966: 30 closed of 70 assignments. Closed buckets: under 10 minutes 4 (hidden, fewer than 10), 10-20 minutes 12
     * (the smallest shown bucket, hidden as well so the 4 cannot be worked out), 20-30 minutes 14. All allocations:
     * 20, 25 and 25, every bucket from hospitals 1 to 3, so all are shown.
     */
    public function testTransportHidesSmallBucketsAndTheirComplement(): void
    {
        $metrics = $this->transportMetrics(closedCount: 30, regularCount: 40, closedValid: 30, regularValid: 40);
        $slice = new ClosedDepartmentSliceData([], [], [], [], [], [], [], [], ['under_10' => 4, '10_20' => 12, '20_30' => 14], ['under_10' => 16, '10_20' => 13, '20_30' => 11], []);
        $hospitals = ['closed' => [1, 2, 3], 'regular' => [1, 2, 3], 'total' => [1, 2, 3], 'closed.transport_valid' => [1, 2, 3], 'regular.transport_valid' => [1, 2, 3]];
        foreach (['under_10', '10_20', '20_30', '30_40', '40_50', '50_60', 'over_60'] as $bucket) {
            $hospitals['closed.transport.'.$bucket] = [1, 2, 3];
            $hospitals['all.transport.'.$bucket] = [1, 2, 3];
        }

        $transport = $this->assembler()->transport($metrics, $slice, new CellSuppressionContext([9], $hospitals));

        self::assertSame(
            [['stats.cell_suppression.cases', null], ['stats.cell_suppression.complementary', null], [null, 46.7]],
            array_map(static fn (ClosedDepartmentDistributionRow $row): array => [$row->suppressionLabel, null === $row->percent ? null : round($row->percent, 1)], \array_slice($transport->closedBuckets, 0, 3)),
        );
        self::assertSame(
            [[null, 28.6], [null, 35.7], [null, 35.7]],
            array_map(static fn (ClosedDepartmentDistributionRow $row): array => [$row->suppressionLabel, null === $row->percent ? null : round($row->percent, 1)], \array_slice($transport->totalBuckets, 0, 3)),
        );
    }

    public function testTransportHidesEveryClosedBucketWhenTheClosedCountIsHidden(): void
    {
        $metrics = $this->transportMetrics(closedCount: 6, regularCount: 40, closedValid: 6, regularValid: 40);
        $slice = new ClosedDepartmentSliceData([], [], [], [], [], [], [], [], ['under_10' => 6], ['under_10' => 40], []);
        $hospitals = ['closed' => [1, 2, 3], 'total' => [1, 2, 3], 'all.transport.under_10' => [1, 2, 3]];

        $transport = $this->assembler()->transport($metrics, $slice, new CellSuppressionContext([9], $hospitals));

        self::assertSame(['stats.cell_suppression.cases'], array_unique(array_map(static fn (ClosedDepartmentDistributionRow $row): ?string => $row->suppressionLabel, $transport->closedBuckets)));
        self::assertNull($transport->totalBuckets[0]->suppressionLabel);
    }

    private function transportMetrics(int $closedCount, int $regularCount, int $closedValid, int $regularValid): ClosedDepartmentMetricsRow
    {
        return new ClosedDepartmentMetricsRow(
            $closedCount + $regularCount, $closedCount, $regularCount, 1, 2,
            0, 0, 0, 0, 0, 0,
            0, 0, 0, 0, 0, 0,
            0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0,
            20.0,
            15.0,
            $closedValid,
            $regularValid,
        );
    }

    private function emptySlice(): ClosedDepartmentSliceData
    {
        return new ClosedDepartmentSliceData([], [], [], [], [], [], [], [], [], [], []);
    }

    public function testTimeSeriesLeavesAMonthWithoutDataAsAGap(): void
    {
        // Imports cover January and March 2026, not February.
        $levels = TimeSeriesDataLevelMap::fromSnapshots(TimeSeriesGrain::Month, [
            new HospitalDataSnapshot(1, 30, null, null, ['2026-01' => 20, '2026-03' => 10], [
                new CoveredPeriod(new \DateTimeImmutable('2026-01-01'), new \DateTimeImmutable('2026-01-31')),
                new CoveredPeriod(new \DateTimeImmutable('2026-03-01'), new \DateTimeImmutable('2026-03-31')),
            ], 2, 0, 0, 0, 0, null, [], []),
        ], true);
        $slice = new ClosedDepartmentSliceData([
            ['year' => 2026, 'month' => 1, 'closed' => 5, 'total' => 20],
            ['year' => 2026, 'month' => 3, 'closed' => 1, 'total' => 10],
        ], [], [], [], [], [], [], [], [], [], []);

        $series = $this->assembler()->timeSeries(
            $slice,
            TimeSeriesGrain::Month,
            new StatisticsPeriodBounds(new \DateTimeImmutable('2026-01-01'), new \DateTimeImmutable('2026-04-01')),
            levels: $levels,
        );

        // 5 of 20 = 25.0 %, 1 of 10 = 10.0 %; February has neither a count nor a share.
        self::assertSame([5, null, 1], $series->counts);
        self::assertSame([25.0, null, 10.0], $series->shares);
        self::assertSame(['complete', 'missing', 'complete'], $series->levels);
    }

    private function assembler(): ClosedDepartmentAssignmentsAssembler
    {
        $router = $this->createStub(UrlGeneratorInterface::class);
        $router->method('generate')->willReturn('/explore/allocation');

        return new ClosedDepartmentAssignmentsAssembler(
            new IdentityTranslator(),
            new ClosedDepartmentExploreUrlFactory($router),
            new MockClock('2026-05-15 10:00:00'),
            new CellSuppressionLabel(new IdentityTranslator()),
        );
    }

    private function criteria(): ClosedDepartmentAssignmentsCriteria
    {
        $filter = new StatisticsFilter(
            StatisticsFilterScope::Public,
            null,
            null,
            StatisticsFilterPeriod::AllTime,
        );

        return new ClosedDepartmentAssignmentsCriteria(
            StatisticsScopeCriteria::public(),
            new StatisticsPeriodBounds(null),
            TimeSeriesGrain::Month,
            $filter,
            true,
        );
    }
}
