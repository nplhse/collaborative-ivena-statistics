<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\Query\Benchmarking;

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
use App\Allocation\Infrastructure\Factory\SpecialityFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Statistics\Application\Contract\AllocationStatsProjectionRebuildInterface;
use App\Statistics\Application\DTO\StatisticsDrawerFilter;
use App\Statistics\Application\DTO\StatisticsPeriodBounds;
use App\Statistics\Application\DTO\StatisticsScopeCriteria;
use App\Statistics\Application\Mapping\AllocationStatsUrgencyProjectionCode;
use App\Statistics\Benchmarking\Infrastructure\Query\BenchmarkAggregationProvider;
use App\Statistics\Benchmarking\Infrastructure\Query\Dto\BenchmarkDistributionRow;
use App\Tests\Statistics\Support\PreciseTransportTimeScenarios;
use App\User\Domain\Factory\UserFactory;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class BenchmarkAggregationProviderTest extends KernelTestCase
{
    public function testAggregatesPrimaryAndComparisonScopesInTwoQueries(): void
    {
        self::bootKernel();

        $user = UserFactory::createOne(['username' => 'benchmark-agg-'.bin2hex(random_bytes(4))]);
        $state = StateFactory::createOne(['name' => 'BenchmarkAggState']);
        $dispatchArea = DispatchAreaFactory::createOne(['name' => 'BenchmarkAggDispatch', 'state' => $state]);
        $hospital = HospitalFactory::createOne([
            'name' => 'BenchmarkAggHospital',
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'tier' => HospitalTier::FULL,
            'location' => HospitalLocation::URBAN,
        ]);

        SpecialityFactory::createOne(['name' => 'BenchmarkAggSpec']);
        DepartmentFactory::createOne(['name' => 'BenchmarkAggDept']);
        AssignmentFactory::createOne(['name' => 'BenchmarkAggAssign']);
        IndicationRawFactory::createOne(['name' => 'BenchmarkAggRaw', 'code' => 912_400]);
        $indication = IndicationNormalizedFactory::createOne(['name' => 'Benchmark STEMI']);

        $import = ImportFactory::createOne(['name' => 'BenchmarkAggImport', 'hospital' => $hospital, 'createdBy' => $user]);

        AllocationFactory::createMany(3, [
            'import' => $import,
            'hospital' => $hospital,
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'gender' => AllocationGender::MALE,
            'urgency' => AllocationUrgency::EMERGENCY,
            'age' => 82,
            'isWithPhysician' => true,
            'requiresResus' => true,
            'indicationNormalized' => $indication,
            'isShock' => true,
            'isPregnant' => false,
            'isWorkAccident' => true,
            'createdAt' => new \DateTimeImmutable('2026-03-15 02:00:00'),
            'arrivalAt' => new \DateTimeImmutable('2026-03-15 02:30:00'),
        ]);

        AllocationFactory::createMany(2, [
            'import' => $import,
            'hospital' => $hospital,
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'gender' => AllocationGender::FEMALE,
            'urgency' => AllocationUrgency::INPATIENT,
            'age' => 45,
            'isWithPhysician' => false,
            'isShock' => true,
            'isPregnant' => true,
            'isWorkAccident' => false,
            'createdAt' => new \DateTimeImmutable('2024-01-10 10:00:00'),
            'arrivalAt' => new \DateTimeImmutable('2024-01-10 10:20:00'),
        ]);

        self::getContainer()->get(AllocationStatsProjectionRebuildInterface::class)->rebuildForImport($import->getId());

        /** @var BenchmarkAggregationProvider $provider */
        $provider = self::getContainer()->get(BenchmarkAggregationProvider::class);

        $result = $provider->aggregate(
            new StatisticsScopeCriteria([$hospital->getId()]),
            new StatisticsPeriodBounds(new \DateTimeImmutable('2026-01-01 00:00:00')),
            StatisticsScopeCriteria::public(),
            new StatisticsPeriodBounds(null),
        );

        self::assertSame(3, $result->primary->total);
        self::assertSame(5, $result->comparison->total);
        self::assertSame(3, $result->primary->withPhysician);
        self::assertSame([3, 0, 3], [$result->primary->shock, $result->primary->pregnant, $result->primary->workAccident]);
        self::assertSame([5, 2, 3], [$result->comparison->shock, $result->comparison->pregnant, $result->comparison->workAccident]);
        self::assertGreaterThan(0, \count($result->distributionRows));
    }

    public function testAggregateForOverviewReturnsCoreKpisAndIndicationRowsOnly(): void
    {
        self::bootKernel();

        $user = UserFactory::createOne(['username' => 'benchmark-ov-'.bin2hex(random_bytes(4))]);
        $state = StateFactory::createOne(['name' => 'BenchmarkOvState']);
        $dispatchArea = DispatchAreaFactory::createOne(['name' => 'BenchmarkOvDispatch', 'state' => $state]);
        $hospital = HospitalFactory::createOne([
            'name' => 'BenchmarkOvHospital',
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'tier' => HospitalTier::FULL,
            'location' => HospitalLocation::URBAN,
        ]);

        SpecialityFactory::createOne(['name' => 'BenchmarkOvSpec']);
        DepartmentFactory::createOne(['name' => 'BenchmarkOvDept']);
        AssignmentFactory::createOne(['name' => 'BenchmarkOvAssign']);
        IndicationRawFactory::createOne(['name' => 'BenchmarkOvRaw', 'code' => 912_410]);
        $indication = IndicationNormalizedFactory::createOne(['name' => 'Benchmark Overview STEMI']);

        $import = ImportFactory::createOne(['name' => 'BenchmarkOvImport', 'hospital' => $hospital, 'createdBy' => $user]);

        AllocationFactory::createMany(3, [
            'import' => $import,
            'hospital' => $hospital,
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'gender' => AllocationGender::MALE,
            'urgency' => AllocationUrgency::EMERGENCY,
            'age' => 82,
            'isWithPhysician' => true,
            'requiresResus' => true,
            'indicationNormalized' => $indication,
            'createdAt' => new \DateTimeImmutable('2026-03-15 02:00:00'),
            'arrivalAt' => new \DateTimeImmutable('2026-03-15 02:30:00'),
        ]);

        self::getContainer()->get(AllocationStatsProjectionRebuildInterface::class)->rebuildForImport($import->getId());

        /** @var BenchmarkAggregationProvider $provider */
        $provider = self::getContainer()->get(BenchmarkAggregationProvider::class);

        $result = $provider->aggregateForOverview(
            new StatisticsScopeCriteria([$hospital->getId()]),
            new StatisticsPeriodBounds(new \DateTimeImmutable('2026-01-01 00:00:00')),
            StatisticsScopeCriteria::public(),
            new StatisticsPeriodBounds(null),
        );

        self::assertSame(3, $result->primary->total);
        self::assertSame(3, $result->primary->withPhysician);
        self::assertSame(3, $result->primary->resus);
        self::assertSame(0, $result->primary->cathlab);
        self::assertEqualsWithDelta(30.0, $result->primary->meanTransportMinutes, 0.001);
        // The overview reads only the indication rows; the comparison side (public, all periods) holds the same 3 allocations.
        self::assertSame(
            [['indication', (string) $indication->getId(), 'Benchmark Overview STEMI', 3, 3]],
            array_map(
                static fn (BenchmarkDistributionRow $row): array => [$row->dimension, $row->bucketKey, $row->bucketLabel, $row->primaryCount, $row->comparisonCount],
                $result->distributionRows,
            ),
        );
    }

    /**
     * 3 emergency allocations with physician and 2 inpatient ones without; the drawer filter "emergency" applies to
     * both sides of the monthly report's self-benchmark (#1039).
     */
    public function testOverviewAppliesTheDrawerFilterToBothSides(): void
    {
        self::bootKernel();

        $user = UserFactory::createOne(['username' => 'benchmark-drawer-'.bin2hex(random_bytes(4))]);
        $state = StateFactory::createOne(['name' => 'BenchmarkDrawerState']);
        $dispatchArea = DispatchAreaFactory::createOne(['name' => 'BenchmarkDrawerDispatch', 'state' => $state]);
        $hospital = HospitalFactory::createOne(['name' => 'BenchmarkDrawerHospital', 'state' => $state, 'dispatchArea' => $dispatchArea]);
        SpecialityFactory::createOne(['name' => 'BenchmarkDrawerSpec']);
        DepartmentFactory::createOne(['name' => 'BenchmarkDrawerDept']);
        AssignmentFactory::createOne(['name' => 'BenchmarkDrawerAssign']);
        IndicationRawFactory::createOne(['name' => 'BenchmarkDrawerRaw', 'code' => 912_420]);
        $indication = IndicationNormalizedFactory::createOne(['name' => 'Benchmark Drawer Indication']);
        $import = ImportFactory::createOne(['name' => 'BenchmarkDrawerImport', 'hospital' => $hospital, 'createdBy' => $user]);
        $defaults = [
            'import' => $import,
            'hospital' => $hospital,
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'indicationNormalized' => $indication,
            'createdAt' => new \DateTimeImmutable('2026-03-15 10:00:00'),
        ];
        AllocationFactory::createMany(3, [...$defaults, 'urgency' => AllocationUrgency::EMERGENCY, 'isWithPhysician' => true]);
        AllocationFactory::createMany(2, [...$defaults, 'urgency' => AllocationUrgency::INPATIENT, 'isWithPhysician' => false]);
        self::getContainer()->get(AllocationStatsProjectionRebuildInterface::class)->rebuildForImport($import->getId());

        /** @var BenchmarkAggregationProvider $provider */
        $provider = self::getContainer()->get(BenchmarkAggregationProvider::class);
        $aggregate = static fn (?StatisticsDrawerFilter $drawerFilter) => $provider->aggregateForOverview(
            new StatisticsScopeCriteria([$hospital->getId()]),
            new StatisticsPeriodBounds(new \DateTimeImmutable('2026-03-01 00:00:00'), new \DateTimeImmutable('2026-04-01 00:00:00')),
            StatisticsScopeCriteria::public(),
            new StatisticsPeriodBounds(null),
            $drawerFilter,
        );
        $primaryIndicationCount = static fn (array $rows): int => array_sum(array_map(
            static fn (BenchmarkDistributionRow $row): int => $row->primaryCount,
            $rows,
        ));

        $unfiltered = $aggregate(null);
        self::assertSame(5, $unfiltered->primary->total);
        self::assertSame(3, $unfiltered->primary->withPhysician);
        self::assertSame(5, $unfiltered->comparison->total);
        self::assertSame(5, $primaryIndicationCount($unfiltered->distributionRows));

        $filtered = $aggregate(new StatisticsDrawerFilter(urgency: AllocationStatsUrgencyProjectionCode::Emergency->value));
        self::assertSame(3, $filtered->primary->total);
        self::assertSame(3, $filtered->primary->withPhysician);
        self::assertSame(3, $filtered->comparison->total);
        self::assertSame(3, $primaryIndicationCount($filtered->distributionRows));
    }

    /**
     * #1041: on the Benchmarking page the drawer filter applies to both sides of the full report.
     *
     * Hospital A (side A): 3 emergency with physician, 2 inpatient. Hospital B: 1 emergency, 4 inpatient.
     * Side B is all hospitals. With "emergency": side A 3, side B 3 + 1 = 4; no inpatient case is left on either side.
     */
    public function testTheFullReportAppliesTheDrawerFilterToBothSides(): void
    {
        self::bootKernel();

        $user = UserFactory::createOne(['username' => 'benchmark-full-drawer-'.bin2hex(random_bytes(4))]);
        $state = StateFactory::createOne(['name' => 'BenchmarkFullDrawerState']);
        $dispatchArea = DispatchAreaFactory::createOne(['name' => 'BenchmarkFullDrawerDispatch', 'state' => $state]);
        $hospitalA = HospitalFactory::createOne(['name' => 'BenchmarkFullDrawerA', 'state' => $state, 'dispatchArea' => $dispatchArea]);
        $hospitalB = HospitalFactory::createOne(['name' => 'BenchmarkFullDrawerB', 'state' => $state, 'dispatchArea' => $dispatchArea]);
        SpecialityFactory::createOne(['name' => 'BenchmarkFullDrawerSpec']);
        DepartmentFactory::createOne(['name' => 'BenchmarkFullDrawerDept']);
        AssignmentFactory::createOne(['name' => 'BenchmarkFullDrawerAssign']);
        IndicationRawFactory::createOne(['name' => 'BenchmarkFullDrawerRaw', 'code' => 912_421]);
        $indication = IndicationNormalizedFactory::createOne(['name' => 'Benchmark Full Drawer Indication']);
        foreach ([[$hospitalA, 3, 2], [$hospitalB, 1, 4]] as [$hospital, $emergency, $inpatient]) {
            $import = ImportFactory::createOne(['name' => 'BenchmarkFullDrawerImport', 'hospital' => $hospital, 'createdBy' => $user]);
            $defaults = [
                'import' => $import,
                'hospital' => $hospital,
                'state' => $state,
                'dispatchArea' => $dispatchArea,
                'indicationNormalized' => $indication,
                'createdAt' => new \DateTimeImmutable('2026-03-15 10:00:00'),
            ];
            AllocationFactory::createMany($emergency, [...$defaults, 'urgency' => AllocationUrgency::EMERGENCY, 'isWithPhysician' => true]);
            AllocationFactory::createMany($inpatient, [...$defaults, 'urgency' => AllocationUrgency::INPATIENT, 'isWithPhysician' => false]);
            self::getContainer()->get(AllocationStatsProjectionRebuildInterface::class)->rebuildForImport($import->getId());
        }

        /** @var BenchmarkAggregationProvider $provider */
        $provider = self::getContainer()->get(BenchmarkAggregationProvider::class);
        $aggregate = static fn (?StatisticsDrawerFilter $drawerFilter) => $provider->aggregate(
            new StatisticsScopeCriteria([$hospitalA->getId()]),
            new StatisticsPeriodBounds(new \DateTimeImmutable('2026-03-01 00:00:00'), new \DateTimeImmutable('2026-04-01 00:00:00')),
            new StatisticsScopeCriteria([$hospitalA->getId(), $hospitalB->getId()]),
            new StatisticsPeriodBounds(new \DateTimeImmutable('2026-03-01 00:00:00'), new \DateTimeImmutable('2026-04-01 00:00:00')),
            $drawerFilter,
        );
        $urgencyCounts = static function (array $rows): array {
            $counts = [];
            foreach ($rows as $row) {
                \assert($row instanceof BenchmarkDistributionRow);
                if ('urgency' === $row->dimension) {
                    $counts[] = [$row->bucketKey, $row->primaryCount, $row->comparisonCount];
                }
            }
            usort($counts, static fn (array $a, array $b): int => strcmp($a[0], $b[0]));

            return $counts;
        };
        $emergency = (string) AllocationStatsUrgencyProjectionCode::Emergency->value;
        $inpatient = (string) AllocationStatsUrgencyProjectionCode::Inpatient->value;

        $unfiltered = $aggregate(null);
        self::assertSame([5, 10], [$unfiltered->primary->total, $unfiltered->comparison->total]);
        self::assertSame([[$emergency, 3, 4], [$inpatient, 2, 6]], $urgencyCounts($unfiltered->distributionRows));

        $filtered = $aggregate(new StatisticsDrawerFilter(urgency: AllocationStatsUrgencyProjectionCode::Emergency->value));
        self::assertSame([3, 4], [$filtered->primary->total, $filtered->comparison->total]);
        self::assertSame([3, 4], [$filtered->primary->withPhysician, $filtered->comparison->withPhysician]);
        self::assertSame([[$emergency, 3, 4]], $urgencyCounts($filtered->distributionRows));
    }

    public function testReturnsEmptyResultForEmptyScopes(): void
    {
        self::bootKernel();

        /** @var BenchmarkAggregationProvider $provider */
        $provider = self::getContainer()->get(BenchmarkAggregationProvider::class);

        $result = $provider->aggregate(
            new StatisticsScopeCriteria([]),
            new StatisticsPeriodBounds(new \DateTimeImmutable('2026-01-01')),
            new StatisticsScopeCriteria([]),
            new StatisticsPeriodBounds(new \DateTimeImmutable('2026-01-01')),
        );

        self::assertTrue($result->hasEmptyPrimaryScope());
    }

    /**
     * 4 cases of one hospital: 2 complete, 1 without age, 1 that arrived before it was created (#2869). So 3 cases
     * have an age and 3 a valid transport time, in the full report and the overview alike.
     */
    public function testCountsTheValuesOfMeansAndMediansWithTheirHospitals(): void
    {
        self::bootKernel();

        $user = UserFactory::createOne(['username' => 'benchmark-valid-'.bin2hex(random_bytes(4))]);
        $state = StateFactory::createOne(['name' => 'BenchmarkValidState']);
        $dispatchArea = DispatchAreaFactory::createOne(['name' => 'BenchmarkValidDispatch', 'state' => $state]);
        $hospital = HospitalFactory::createOne([
            'name' => 'BenchmarkValidHospital',
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'tier' => HospitalTier::FULL,
            'location' => HospitalLocation::URBAN,
        ]);
        SpecialityFactory::createOne(['name' => 'BenchmarkValidSpec']);
        DepartmentFactory::createOne(['name' => 'BenchmarkValidDept']);
        AssignmentFactory::createOne(['name' => 'BenchmarkValidAssign']);
        IndicationRawFactory::createOne(['name' => 'BenchmarkValidRaw', 'code' => 912_402]);
        $indication = IndicationNormalizedFactory::createOne(['name' => 'Benchmark Valid Indication']);
        $import = ImportFactory::createOne(['name' => 'BenchmarkValidImport', 'hospital' => $hospital, 'createdBy' => $user]);

        $created = new \DateTimeImmutable('2026-03-15 10:00:00');
        $withoutAge = null;
        foreach ([[70, '10:20'], [60, '10:30'], [null, '10:40'], [50, '09:50']] as [$age, $arrival]) {
            $allocation = AllocationFactory::createOne([
                'import' => $import,
                'hospital' => $hospital,
                'state' => $state,
                'dispatchArea' => $dispatchArea,
                'indicationNormalized' => $indication,
                'age' => $age ?? 40,
                'createdAt' => $created,
                'arrivalAt' => new \DateTimeImmutable('2026-03-15 '.$arrival.':00'),
            ]);
            $withoutAge = null === $age ? $allocation->getId() : $withoutAge;
        }
        self::getContainer()->get(AllocationStatsProjectionRebuildInterface::class)->rebuildForImport($import->getId());
        // Allocations always have an age, but the projection column is nullable and the queries read it so.
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE allocation_stats_projection SET age = NULL WHERE id = ?', [$withoutAge]);

        /** @var BenchmarkAggregationProvider $provider */
        $provider = self::getContainer()->get(BenchmarkAggregationProvider::class);
        $scope = new StatisticsScopeCriteria([$hospital->getId()]);
        $period = new StatisticsPeriodBounds(new \DateTimeImmutable('2026-01-01 00:00:00'));

        foreach ([
            'full report' => $provider->aggregate($scope, $period, $scope, $period, withHospitals: true),
            'overview' => $provider->aggregateForOverview($scope, $period, $scope, $period, withHospitals: true),
        ] as $name => $result) {
            self::assertSame([4, 3, 3], [$result->primary->total, $result->primary->ageValid, $result->primary->transportValid], $name);
            self::assertSame([$hospital->getId()], $result->primaryHospitalsByCell['age_valid'] ?? null, $name);
            self::assertSame([$hospital->getId()], $result->comparisonHospitalsByCell['transport_valid'] ?? null, $name);
        }
    }

    public function testMedianTransportUsesPreciseTimestampMinutesNotRoundedProjectionField(): void
    {
        self::bootKernel();

        $user = UserFactory::createOne(['username' => 'benchmark-transport-'.bin2hex(random_bytes(4))]);
        $state = StateFactory::createOne(['name' => 'BenchmarkTransportState']);
        $dispatchArea = DispatchAreaFactory::createOne(['name' => 'BenchmarkTransportDispatch', 'state' => $state]);
        $hospital = HospitalFactory::createOne([
            'name' => 'BenchmarkTransportHospital',
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'tier' => HospitalTier::FULL,
            'location' => HospitalLocation::URBAN,
        ]);

        SpecialityFactory::createOne(['name' => 'BenchmarkTransportSpec']);
        DepartmentFactory::createOne(['name' => 'BenchmarkTransportDept']);
        AssignmentFactory::createOne(['name' => 'BenchmarkTransportAssign']);
        IndicationRawFactory::createOne(['name' => 'BenchmarkTransportRaw', 'code' => 912_401]);
        $indication = IndicationNormalizedFactory::createOne(['name' => 'Benchmark Transport Indication']);

        $import = ImportFactory::createOne(['name' => 'BenchmarkTransportImport', 'hospital' => $hospital, 'createdBy' => $user]);

        foreach (PreciseTransportTimeScenarios::allocations() as $times) {
            AllocationFactory::createOne([
                'import' => $import,
                'hospital' => $hospital,
                'state' => $state,
                'dispatchArea' => $dispatchArea,
                'indicationNormalized' => $indication,
                'createdAt' => $times['createdAt'],
                'arrivalAt' => $times['arrivalAt'],
            ]);
        }

        self::getContainer()->get(AllocationStatsProjectionRebuildInterface::class)->rebuildForImport($import->getId());

        /** @var BenchmarkAggregationProvider $provider */
        $provider = self::getContainer()->get(BenchmarkAggregationProvider::class);

        $result = $provider->aggregate(
            new StatisticsScopeCriteria([$hospital->getId()]),
            new StatisticsPeriodBounds(new \DateTimeImmutable('2026-01-01 00:00:00')),
            new StatisticsScopeCriteria([$hospital->getId()]),
            new StatisticsPeriodBounds(new \DateTimeImmutable('2026-01-01 00:00:00')),
        );

        self::assertSame(3, $result->primary->total);
        self::assertNotNull($result->primary->medianTransportMinutes);
        self::assertEqualsWithDelta(
            PreciseTransportTimeScenarios::PRECISE_MEDIAN_MINUTES,
            $result->primary->medianTransportMinutes,
            0.001,
        );
        self::assertNotEquals(
            PreciseTransportTimeScenarios::ROUNDED_MINUTES_MEDIAN,
            $result->primary->medianTransportMinutes,
        );
        self::assertNotNull($result->primary->meanTransportMinutes);
        self::assertEqualsWithDelta(
            PreciseTransportTimeScenarios::PRECISE_MEAN_MINUTES,
            $result->primary->meanTransportMinutes,
            0.001,
        );
    }
}
