<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\Query\ClosedDepartmentAssignments;

use App\Allocation\Domain\Enum\AllocationGender;
use App\Allocation\Domain\Enum\AllocationUrgency;
use App\Allocation\Domain\Enum\HospitalLocation;
use App\Allocation\Domain\Enum\HospitalTier;
use App\Allocation\Infrastructure\Factory\AllocationFactory;
use App\Allocation\Infrastructure\Factory\AssignmentFactory;
use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\IndicationNormalizedFactory;
use App\Allocation\Infrastructure\Factory\IndicationRawFactory;
use App\Allocation\Infrastructure\Factory\InfectionFactory;
use App\Allocation\Infrastructure\Factory\OccasionFactory;
use App\Allocation\Infrastructure\Factory\SpecialityFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Statistics\Application\Contract\AllocationStatsProjectionRebuildInterface;
use App\Statistics\Application\DTO\StatisticsScopeCriteria;
use App\Statistics\Application\TimeSeries\TimeSeriesGrain;
use App\Statistics\ClosedDepartmentAssignments\Infrastructure\Query\ClosedDepartmentMetricsQuery;
use App\Statistics\ClosedDepartmentAssignments\Infrastructure\Query\ClosedDepartmentSliceQuery;
use App\Statistics\ClosedDepartmentAssignments\Infrastructure\Query\Dto\ClosedDepartmentSliceData;
use App\User\Domain\Factory\UserFactory;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * Fixture (hospital scope, period 2026):
 *  - 4 closed allocations in department A, Sunday 2026-03-01 09:00, 24 min transport, male, emergency (SK1),
 *    with physician, all named relations set;
 *  - 6 regular allocations in department B, Monday 2026-03-02 10:00, 18 min transport, male, inpatient,
 *    without physician, same speciality, assignment, indication and occasion, no infection;
 *  - 1 closed allocation in department A on 2025-01-01, outside the period.
 */
#[ResetDatabase]
final class ClosedDepartmentMetricsQueryTest extends KernelTestCase
{
    private const string FROM = '2026-01-01 00:00:00';
    private const string TO_EXCLUSIVE = '2027-01-01 00:00:00';

    private StatisticsScopeCriteria $scope;

    /** @var array<string, int> */
    private array $ids = [];

    public function testKpisCountClosedAllocationsAndDepartments(): void
    {
        $this->seedClosedAndRegularAllocations();

        $kpis = $this->metricsQuery()->fetchKpis(...$this->period(), scope: $this->scope);

        self::assertSame(10, $kpis->totalCount);
        self::assertSame(4, $kpis->closedCount);
        self::assertSame(1, $kpis->closedDepartmentCount);
        self::assertSame(2, $kpis->totalDepartmentCount);
        // The KPI read does not compute the partition counts; they stay 0.
        self::assertSame(0, $kpis->closedSk1);
        self::assertSame(0, $kpis->closedMale);
        self::assertEqualsWithDelta(24.0, (float) $kpis->closedMeanTransportMinutes, 0.01);
    }

    public function testMetricsPartitionClosedAndRegularAllocations(): void
    {
        $this->seedClosedAndRegularAllocations();

        $metrics = $this->metricsQuery()->fetch(...$this->period(), scope: $this->scope);

        self::assertSame(10, $metrics->totalCount);
        self::assertSame(4, $metrics->closedCount);
        self::assertSame(6, $metrics->regularCount);
        self::assertSame(1, $metrics->closedDepartmentCount);
        self::assertSame(2, $metrics->totalDepartmentCount);
        self::assertSame(4, $metrics->closedSk1);
        self::assertSame(0, $metrics->regularSk1);
        self::assertSame(4, $metrics->closedWithPhysician);
        self::assertSame(0, $metrics->regularWithPhysician);
        self::assertSame(4, $metrics->closedMale);
        self::assertSame(6, $metrics->regularMale);
        self::assertSame(0, $metrics->closedFemale);
        self::assertSame(0, $metrics->regularFemale);
        self::assertSame(0, $metrics->closedOther);
        self::assertSame(0, $metrics->regularOther);
        self::assertEqualsWithDelta(24.0, (float) $metrics->closedMeanTransportMinutes, 0.01);
        self::assertEqualsWithDelta(18.0, (float) $metrics->regularMeanTransportMinutes, 0.01);
    }

    public function testRankingsCountClosedAllocationsPerEntity(): void
    {
        $this->seedClosedAndRegularAllocations();

        $slice = $this->sliceQuery()->fetchRankings(...$this->period(), scope: $this->scope);

        // Departments and specialities: total = all allocations of the entity; entities without a closed one are left out.
        self::assertSame([
            ['id' => $this->ids['departmentA'], 'name' => 'CdaDeptA', 'closed' => 4, 'total' => 4],
        ], $slice->departments);
        self::assertSame([
            ['id' => $this->ids['speciality'], 'name' => 'CdaMetricsSpec', 'closed' => 4, 'total' => 10],
        ], $slice->specialities);
        // Indications, occasions, assignments and infections count only the closed allocations.
        self::assertSame([
            ['id' => $this->ids['indication'], 'name' => 'CdaIndication', 'closed' => 4, 'total' => 4],
        ], $slice->indications);
        self::assertSame([
            ['id' => $this->ids['occasion'], 'name' => 'CdaOccasion', 'closed' => 4, 'total' => 4],
        ], $slice->occasions);
        self::assertSame([
            ['id' => $this->ids['assignment'], 'name' => 'CdaMetricsAssign', 'closed' => 4, 'total' => 4],
        ], $slice->assignments);
        self::assertSame([
            ['id' => $this->ids['infection'], 'name' => 'CdaMetricsInfection', 'closed' => 4, 'total' => 4],
        ], $slice->infections);
    }

    public function testDispatchAreaRankingCountsClosedAllocations(): void
    {
        $this->seedClosedAndRegularAllocations();

        $slice = $this->sliceQuery()->fetchKinds(...$this->period(), scope: $this->scope, kinds: ['dispatch_area']);

        // Like the indication ranking, the dispatch area ranking counts only the closed allocations.
        self::assertSame([
            ['id' => $this->ids['dispatchArea'], 'name' => 'CdaMetricsDispatch', 'closed' => 4, 'total' => 4],
        ], $slice->dispatchAreas);
    }

    public function testSummaryCountsPerMonthAndClosedPerWeekdayAndTwoHourSlot(): void
    {
        $this->seedClosedAndRegularAllocations();

        $slice = $this->sliceQuery()->fetchSummary(...$this->period(), scope: $this->scope);

        self::assertSame([['year' => 2026, 'month' => 3, 'closed' => 4, 'total' => 10]], $slice->timeSeriesRows);
        // Only cells with closed allocations are kept: Sunday (ISO weekday 7) 09:00 is slot 4 (08:00–10:00);
        // Monday has no closed allocation.
        self::assertSame([['weekday' => 7, 'twoHourSlot' => 4, 'count' => 4]], $slice->weekdayDayTimeCells);
    }

    public function testDayGrainSplitsTheTimeSeriesPerDay(): void
    {
        $this->seedClosedAndRegularAllocations();

        $expected = [
            ['year' => 2026, 'month' => 3, 'closed' => 4, 'total' => 4, 'day' => 1],
            ['year' => 2026, 'month' => 3, 'closed' => 0, 'total' => 6, 'day' => 2],
        ];

        // The summary read and the per-kind read build the time series with different SQL; both must agree.
        $summary = $this->sliceQuery()->fetchSummary(...$this->period(), scope: $this->scope, timeSeriesGrain: TimeSeriesGrain::Day);
        $timeSeriesOnly = $this->sliceQuery()->fetchKinds(...$this->period(), scope: $this->scope, kinds: ['time_series'], timeSeriesGrain: TimeSeriesGrain::Day);

        self::assertEqualsCanonicalizing($expected, $summary->timeSeriesRows);
        self::assertEqualsCanonicalizing($expected, $timeSeriesOnly->timeSeriesRows);
    }

    public function testDetailsBucketTheTransportTimesOfClosedAndRegularAllocations(): void
    {
        $this->seedClosedAndRegularAllocations();

        // 24 minutes falls into [20, 30), 18 minutes into [10, 20).
        $slice = $this->sliceQuery()->fetchDetails(...$this->period(), scope: $this->scope);

        self::assertSame(['20_30' => 4], $slice->closedTransportBuckets);
        self::assertSame(['10_20' => 6], $slice->regularTransportBuckets);
    }

    /**
     * #2966: the hospitals behind the transport-time buckets of the closed (24 minutes) and of all assignments (24 and
     * 18 minutes). Buckets without allocations have no hospital.
     */
    public function testHospitalsByCellCarryTheTransportTimeBuckets(): void
    {
        $this->seedClosedAndRegularAllocations();
        $hospitalId = $this->scope->hospitalIds[0] ?? null;

        $hospitals = $this->metricsQuery()->hospitalsByCell(...$this->period(), scope: $this->scope);

        self::assertSame([$hospitalId], $hospitals['closed.transport.20_30']);
        self::assertSame([], $hospitals['closed.transport.10_20'] ?? []);
        self::assertSame([$hospitalId], $hospitals['all.transport.10_20']);
        self::assertSame([$hospitalId], $hospitals['all.transport.20_30']);
        self::assertSame([], $hospitals['all.transport.unknown'] ?? []);
    }

    /**
     * @param \Closure(ClosedDepartmentSliceQuery, \DateTimeImmutable, \DateTimeImmutable, StatisticsScopeCriteria): ClosedDepartmentSliceData $read
     * @param list<string>                                                                                                                     $filledParts
     */
    #[DataProvider('partialReadProvider')]
    public function testEachReadFillsOnlyItsOwnParts(\Closure $read, array $filledParts): void
    {
        $this->seedClosedAndRegularAllocations();

        $slice = $read($this->sliceQuery(), new \DateTimeImmutable(self::FROM), new \DateTimeImmutable(self::TO_EXCLUSIVE), $this->scope);

        foreach (get_object_vars($slice) as $part => $rows) {
            self::assertSame(\in_array($part, $filledParts, true), [] !== $rows, $part);
        }
    }

    /**
     * @return iterable<string, array{\Closure(ClosedDepartmentSliceQuery, \DateTimeImmutable, \DateTimeImmutable, StatisticsScopeCriteria): ClosedDepartmentSliceData, list<string>}>
     */
    public static function partialReadProvider(): iterable
    {
        $rankings = ['departments', 'specialities', 'indications', 'occasions', 'assignments', 'infections'];
        $summary = ['timeSeriesRows', 'weekdayDayTimeCells'];
        $details = ['closedTransportBuckets', 'regularTransportBuckets'];

        yield 'fetch' => [
            static fn (ClosedDepartmentSliceQuery $q, \DateTimeImmutable $from, \DateTimeImmutable $toExclusive, StatisticsScopeCriteria $scope): ClosedDepartmentSliceData => $q->fetch($from, $toExclusive, $scope),
            [...$summary, ...$rankings, 'dispatchAreas', ...$details],
        ];
        yield 'fetchSummary' => [
            static fn (ClosedDepartmentSliceQuery $q, \DateTimeImmutable $from, \DateTimeImmutable $toExclusive, StatisticsScopeCriteria $scope): ClosedDepartmentSliceData => $q->fetchSummary($from, $toExclusive, $scope),
            $summary,
        ];
        yield 'fetchRankings' => [
            static fn (ClosedDepartmentSliceQuery $q, \DateTimeImmutable $from, \DateTimeImmutable $toExclusive, StatisticsScopeCriteria $scope): ClosedDepartmentSliceData => $q->fetchRankings($from, $toExclusive, $scope),
            $rankings,
        ];
        yield 'fetchDetails' => [
            static fn (ClosedDepartmentSliceQuery $q, \DateTimeImmutable $from, \DateTimeImmutable $toExclusive, StatisticsScopeCriteria $scope): ClosedDepartmentSliceData => $q->fetchDetails($from, $toExclusive, $scope),
            $details,
        ];
        yield 'fetchKinds department' => [
            static fn (ClosedDepartmentSliceQuery $q, \DateTimeImmutable $from, \DateTimeImmutable $toExclusive, StatisticsScopeCriteria $scope): ClosedDepartmentSliceData => $q->fetchKinds($from, $toExclusive, $scope, ['department']),
            ['departments'],
        ];
        yield 'fetchKinds dispatch area' => [
            static fn (ClosedDepartmentSliceQuery $q, \DateTimeImmutable $from, \DateTimeImmutable $toExclusive, StatisticsScopeCriteria $scope): ClosedDepartmentSliceData => $q->fetchKinds($from, $toExclusive, $scope, ['dispatch_area']),
            ['dispatchAreas'],
        ];
    }

    public function testMissingArrivalTimesAreUnknownBucketsAndExcludedFromMeanBuckets(): void
    {
        self::bootKernel();

        $user = UserFactory::createOne(['username' => 'cda-missing-'.bin2hex(random_bytes(4))]);
        $state = StateFactory::createOne(['name' => 'CdaMissingState']);
        $dispatchArea = DispatchAreaFactory::createOne(['name' => 'CdaMissingDispatch', 'state' => $state]);
        $hospital = HospitalFactory::createOne([
            'name' => 'CdaMissingHospital',
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'tier' => HospitalTier::FULL,
            'location' => HospitalLocation::URBAN,
        ]);
        DepartmentFactory::createOne(['name' => 'CdaMissingDept']);
        SpecialityFactory::createOne(['name' => 'CdaMissingSpec']);
        AssignmentFactory::createOne(['name' => 'CdaMissingAssign']);
        IndicationRawFactory::createOne(['name' => 'CdaMissingRaw', 'code' => 912_703]);
        $import = ImportFactory::createOne(['name' => 'CdaMissingImport', 'hospital' => $hospital, 'createdBy' => $user]);

        AllocationFactory::createMany(3, [
            'import' => $import,
            'hospital' => $hospital,
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'departmentWasClosed' => true,
            'gender' => AllocationGender::MALE,
            'urgency' => AllocationUrgency::EMERGENCY,
            'createdAt' => new \DateTimeImmutable('2026-03-10 09:00:00'),
            'arrivalAt' => new \DateTimeImmutable('2026-03-10 09:20:00'),
        ]);
        $unknownTransport = AllocationFactory::createOne([
            'import' => $import,
            'hospital' => $hospital,
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'departmentWasClosed' => true,
            'gender' => AllocationGender::MALE,
            'urgency' => AllocationUrgency::EMERGENCY,
            'createdAt' => new \DateTimeImmutable('2026-03-10 11:00:00'),
            'arrivalAt' => new \DateTimeImmutable('2026-03-10 11:20:00'),
        ]);

        self::getContainer()->get(AllocationStatsProjectionRebuildInterface::class)->rebuildForImport($import->getId());
        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE allocation_stats_projection SET transport_time_minutes = -1 WHERE id = :id',
            ['id' => $unknownTransport->getId()],
        );

        $scope = new StatisticsScopeCriteria([$hospital->getId()]);

        $metrics = $this->metricsQuery()->fetch(...$this->period(), scope: $scope);

        self::assertSame(4, $metrics->closedCount);
        self::assertSame(4, $metrics->closedMale);
        self::assertEqualsWithDelta(20.0, (float) $metrics->closedMeanTransportMinutes, 0.01);

        $slice = $this->sliceQuery()->fetch(...$this->period(), scope: $scope, timeSeriesGrain: TimeSeriesGrain::Month);

        self::assertSame(1, $slice->closedTransportBuckets['unknown'] ?? 0);
    }

    private function seedClosedAndRegularAllocations(): void
    {
        self::bootKernel();

        $user = UserFactory::createOne(['username' => 'cda-metrics-'.bin2hex(random_bytes(4))]);
        $state = StateFactory::createOne(['name' => 'CdaMetricsState']);
        $dispatchArea = DispatchAreaFactory::createOne(['name' => 'CdaMetricsDispatch', 'state' => $state]);
        $hospital = HospitalFactory::createOne([
            'name' => 'CdaMetricsHospital',
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'tier' => HospitalTier::FULL,
            'location' => HospitalLocation::URBAN,
        ]);
        $departmentA = DepartmentFactory::createOne(['name' => 'CdaDeptA']);
        $departmentB = DepartmentFactory::createOne(['name' => 'CdaDeptB']);
        $speciality = SpecialityFactory::createOne(['name' => 'CdaMetricsSpec']);
        $assignment = AssignmentFactory::createOne(['name' => 'CdaMetricsAssign']);
        $infection = InfectionFactory::createOne(['name' => 'CdaMetricsInfection']);
        $indicationRaw = IndicationRawFactory::createOne(['name' => 'CdaMetricsRaw', 'code' => 912_701]);
        $indication = IndicationNormalizedFactory::createOne(['name' => 'CdaIndication']);
        $occasion = OccasionFactory::createOne(['name' => 'CdaOccasion']);
        $import = ImportFactory::createOne(['name' => 'CdaMetricsImport', 'hospital' => $hospital, 'createdBy' => $user]);

        $common = [
            'import' => $import,
            'hospital' => $hospital,
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'gender' => AllocationGender::MALE,
            'indicationRaw' => $indicationRaw,
            'secondaryTransport' => null,
            'assessment' => null,
        ];

        AllocationFactory::createMany(4, [
            ...$common,
            'department' => $departmentA,
            'speciality' => $speciality,
            'assignment' => $assignment,
            'infection' => $infection,
            'departmentWasClosed' => true,
            'urgency' => AllocationUrgency::EMERGENCY,
            'isWithPhysician' => true,
            'requiresResus' => true,
            'indicationNormalized' => $indication,
            'occasion' => $occasion,
            'createdAt' => new \DateTimeImmutable('2026-03-01 09:00:00'),
            'arrivalAt' => new \DateTimeImmutable('2026-03-01 09:24:00'),
        ]);
        AllocationFactory::createMany(6, [
            ...$common,
            'department' => $departmentB,
            'speciality' => $speciality,
            'assignment' => $assignment,
            'infection' => null,
            'departmentWasClosed' => false,
            'urgency' => AllocationUrgency::INPATIENT,
            'isWithPhysician' => false,
            'requiresResus' => false,
            'indicationNormalized' => $indication,
            'occasion' => $occasion,
            'createdAt' => new \DateTimeImmutable('2026-03-02 10:00:00'),
            'arrivalAt' => new \DateTimeImmutable('2026-03-02 10:18:00'),
        ]);
        AllocationFactory::createOne([
            ...$common,
            'department' => $departmentA,
            'speciality' => $speciality,
            'assignment' => $assignment,
            'infection' => null,
            'departmentWasClosed' => true,
            'urgency' => AllocationUrgency::EMERGENCY,
            'indicationNormalized' => null,
            'occasion' => null,
            'createdAt' => new \DateTimeImmutable('2025-01-01 09:00:00'),
            'arrivalAt' => new \DateTimeImmutable('2025-01-01 09:10:00'),
        ]);

        self::getContainer()->get(AllocationStatsProjectionRebuildInterface::class)->rebuildForImport($import->getId());

        $this->scope = new StatisticsScopeCriteria([$hospital->getId()]);
        $this->ids = [
            'dispatchArea' => $dispatchArea->getId(),
            'departmentA' => $departmentA->getId(),
            'departmentB' => $departmentB->getId(),
            'speciality' => $speciality->getId(),
            'assignment' => $assignment->getId(),
            'infection' => $infection->getId(),
            'indication' => $indication->getId(),
            'occasion' => $occasion->getId(),
        ];
    }

    /**
     * @return array{from: \DateTimeImmutable, toExclusive: \DateTimeImmutable}
     */
    private function period(): array
    {
        return ['from' => new \DateTimeImmutable(self::FROM), 'toExclusive' => new \DateTimeImmutable(self::TO_EXCLUSIVE)];
    }

    private function metricsQuery(): ClosedDepartmentMetricsQuery
    {
        return self::getContainer()->get(ClosedDepartmentMetricsQuery::class);
    }

    private function sliceQuery(): ClosedDepartmentSliceQuery
    {
        return self::getContainer()->get(ClosedDepartmentSliceQuery::class);
    }
}
