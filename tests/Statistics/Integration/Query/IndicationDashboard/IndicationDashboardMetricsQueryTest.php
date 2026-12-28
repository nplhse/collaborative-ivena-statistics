<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\Query\IndicationDashboard;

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
use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\Application\DTO\StatisticsFilterPeriod;
use App\Statistics\Application\DTO\StatisticsFilterScope;
use App\Statistics\Application\DTO\StatisticsScopeCriteria;
use App\Statistics\Application\Mapping\AllocationStatsDayTimeBucketProjectionCode;
use App\Statistics\Application\Mapping\AllocationStatsHospitalLocationProjectionCode;
use App\Statistics\Application\Mapping\AllocationStatsHospitalTierProjectionCode;
use App\Statistics\Application\Mapping\AllocationStatsUrgencyProjectionCode;
use App\Statistics\Application\StatisticsPeriodResolver;
use App\Statistics\Infrastructure\Query\IndicationDashboard\IndicationDashboardMetricsQuery;
use App\Tests\Statistics\Support\PreciseTransportTimeScenarios;
use App\User\Domain\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class IndicationDashboardMetricsQueryTest extends KernelTestCase
{
    use ClockSensitiveTrait;

    public function testCountsIndicationAndBaselineWithDayTimeBucket(): void
    {
        self::mockTime('2026-05-15 10:00:00');
        self::bootKernel();

        $user = UserFactory::createOne(['username' => 'indication-metrics-'.bin2hex(random_bytes(4))]);
        $state = StateFactory::createOne(['name' => 'IndicationMetricsState']);
        $dispatchArea = DispatchAreaFactory::createOne(['name' => 'IndicationMetricsDispatch', 'state' => $state]);
        $hospital = HospitalFactory::createOne([
            'name' => 'IndicationMetricsHospital',
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'tier' => HospitalTier::FULL,
            'location' => HospitalLocation::URBAN,
        ]);

        SpecialityFactory::createOne(['name' => 'IndicationMetricsSpec']);
        DepartmentFactory::createOne(['name' => 'IndicationMetricsDept']);
        AssignmentFactory::createOne(['name' => 'IndicationMetricsAssign']);
        IndicationRawFactory::createOne(['name' => 'IndicationMetricsRaw', 'code' => 912_349]);

        $targetIndication = IndicationNormalizedFactory::createOne(['name' => 'STEMI Target']);
        $otherIndication = IndicationNormalizedFactory::createOne(['name' => 'Other Indication']);

        $import = ImportFactory::createOne(['name' => 'IndicationMetricsImport', 'hospital' => $hospital, 'createdBy' => $user]);

        AllocationFactory::createMany(5, [
            'import' => $import,
            'hospital' => $hospital,
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'gender' => AllocationGender::MALE,
            'urgency' => AllocationUrgency::EMERGENCY,
            'age' => 85,
            'isWithPhysician' => true,
            'requiresResus' => true,
            'indicationNormalized' => $targetIndication,
            'isShock' => true,
            'isPregnant' => false,
            'isWorkAccident' => true,
            'createdAt' => new \DateTimeImmutable('2026-03-01 02:00:00'),
            'arrivalAt' => new \DateTimeImmutable('2026-03-01 02:30:00'),
        ]);

        AllocationFactory::createMany(10, [
            'import' => $import,
            'hospital' => $hospital,
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'gender' => AllocationGender::FEMALE,
            'urgency' => AllocationUrgency::INPATIENT,
            'age' => 40,
            'isWithPhysician' => false,
            'indicationNormalized' => $otherIndication,
            'isShock' => true,
            'isPregnant' => true,
            'isWorkAccident' => false,
            'createdAt' => new \DateTimeImmutable('2026-03-02 10:00:00'),
            'arrivalAt' => new \DateTimeImmutable('2026-03-02 10:20:00'),
        ]);

        $rebuilder = self::getContainer()->get(AllocationStatsProjectionRebuildInterface::class);
        $rebuilder->rebuildForImport($import->getId());

        $filter = new StatisticsFilter(
            StatisticsFilterScope::Hospital,
            $hospital->getId(),
            null,
            StatisticsFilterPeriod::Last12Months,
        );
        $bounds = StatisticsPeriodResolver::resolve($filter);
        $scope = new StatisticsScopeCriteria([$hospital->getId()]);

        $query = self::getContainer()->get(IndicationDashboardMetricsQuery::class);
        $row = $query->fetch([$targetIndication->getId()], $bounds->from, $bounds->toExclusive, $scope);

        self::assertSame(5, $row->totalIndication);
        self::assertSame(10, $row->totalBaseline);
        self::assertSame(5, $row->withPhysicianIndication);
        self::assertSame(5, $row->nightDaytimeIndication);
        self::assertSame([5, 0, 5], [$row->shockIndication, $row->pregnantIndication, $row->workAccidentIndication]);
        self::assertSame([10, 10, 0], [$row->shockBaseline, $row->pregnantBaseline, $row->workAccidentBaseline]);
        self::assertGreaterThan($row->rate($row->withPhysicianBaseline, $row->totalBaseline), $row->rate($row->withPhysicianIndication, $row->totalIndication));

        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        $nightBucket = $connection->fetchOne(
            'SELECT day_time_bucket_code FROM allocation_stats_projection WHERE indication_normalized_id = :id LIMIT 1',
            ['id' => $targetIndication->getId()],
        );
        self::assertSame((string) AllocationStatsDayTimeBucketProjectionCode::Night->value, (string) $nightBucket);
    }

    /**
     * Subject: 4 cases, 1 of them arrived before it was created. Baseline: 6 cases, 2 of them so (#2869). So the
     * subject has 3 valid transport times and the baseline 4; every case has an age.
     */
    public function testCountsTheValuesOfMeansAndMediansWithTheirHospitals(): void
    {
        self::mockTime('2026-05-15 10:00:00');
        self::bootKernel();

        $user = UserFactory::createOne(['username' => 'indication-valid-'.bin2hex(random_bytes(4))]);
        $state = StateFactory::createOne(['name' => 'IndicationValidState']);
        $dispatchArea = DispatchAreaFactory::createOne(['name' => 'IndicationValidDispatch', 'state' => $state]);
        $hospital = HospitalFactory::createOne([
            'name' => 'IndicationValidHospital',
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'tier' => HospitalTier::FULL,
            'location' => HospitalLocation::URBAN,
        ]);
        SpecialityFactory::createOne(['name' => 'IndicationValidSpec']);
        DepartmentFactory::createOne(['name' => 'IndicationValidDept']);
        AssignmentFactory::createOne(['name' => 'IndicationValidAssign']);
        IndicationRawFactory::createOne(['name' => 'IndicationValidRaw', 'code' => 912_350]);
        $subject = IndicationNormalizedFactory::createOne(['name' => 'Valid Subject']);
        $other = IndicationNormalizedFactory::createOne(['name' => 'Valid Other']);
        $import = ImportFactory::createOne(['name' => 'IndicationValidImport', 'hospital' => $hospital, 'createdBy' => $user]);

        $created = new \DateTimeImmutable('2026-03-01 10:00:00');
        foreach ([[$subject, 3, '+20 minutes'], [$subject, 1, '-5 minutes'], [$other, 4, '+30 minutes'], [$other, 2, '-5 minutes']] as [$indication, $count, $arrival]) {
            AllocationFactory::createMany($count, [
                'import' => $import,
                'hospital' => $hospital,
                'state' => $state,
                'dispatchArea' => $dispatchArea,
                'age' => 60,
                'indicationNormalized' => $indication,
                'createdAt' => $created,
                'arrivalAt' => $created->modify($arrival),
            ]);
        }
        self::getContainer()->get(AllocationStatsProjectionRebuildInterface::class)->rebuildForImport($import->getId());

        $query = self::getContainer()->get(IndicationDashboardMetricsQuery::class);
        $scope = new StatisticsScopeCriteria([$hospital->getId()]);
        $from = new \DateTimeImmutable('2026-01-01 00:00:00');
        $row = $query->fetch([$subject->getId()], $from, null, $scope);
        $hospitals = $query->hospitalsByCell([$subject->getId()], $from, null, $scope);

        self::assertSame([4, 6, 4, 6, 3, 4], [$row->totalIndication, $row->totalBaseline, $row->ageValidIndication, $row->ageValidBaseline, $row->transportValidIndication, $row->transportValidBaseline]);
        self::assertSame([[$hospital->getId()], [$hospital->getId()]], [$hospitals['subject']['transport_valid'] ?? null, $hospitals['baseline']['transport_valid'] ?? null]);
    }

    public function testFiltersByLocationAndTierScope(): void
    {
        self::bootKernel();

        $user = UserFactory::createOne(['username' => 'indication-metrics-scope-'.bin2hex(random_bytes(4))]);
        $state = StateFactory::createOne(['name' => 'IndicationMetricsScopeState']);
        $dispatchArea = DispatchAreaFactory::createOne(['name' => 'IndicationMetricsScopeDispatch', 'state' => $state]);
        $hospital = HospitalFactory::createOne([
            'name' => 'IndicationMetricsScopeHospital',
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'tier' => HospitalTier::FULL,
            'location' => HospitalLocation::URBAN,
        ]);

        SpecialityFactory::createOne(['name' => 'IndicationMetricsScopeSpec']);
        DepartmentFactory::createOne(['name' => 'IndicationMetricsScopeDept']);
        AssignmentFactory::createOne(['name' => 'IndicationMetricsScopeAssign']);
        IndicationRawFactory::createOne(['name' => 'IndicationMetricsScopeRaw', 'code' => 912_352]);

        $targetIndication = IndicationNormalizedFactory::createOne(['name' => 'Scope Target']);

        $import = ImportFactory::createOne(['name' => 'IndicationMetricsScopeImport', 'hospital' => $hospital, 'createdBy' => $user]);

        AllocationFactory::createOne([
            'import' => $import,
            'hospital' => $hospital,
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'indicationNormalized' => $targetIndication,
            'createdAt' => new \DateTimeImmutable('2026-03-01 10:00:00'),
            'arrivalAt' => new \DateTimeImmutable('2026-03-01 10:20:00'),
        ]);

        self::getContainer()->get(AllocationStatsProjectionRebuildInterface::class)->rebuildForImport($import->getId());

        $scope = new StatisticsScopeCriteria(
            null,
            [AllocationStatsHospitalLocationProjectionCode::Urban->value],
            [AllocationStatsHospitalTierProjectionCode::Full->value],
        );

        $row = self::getContainer()->get(IndicationDashboardMetricsQuery::class)
            ->fetch([$targetIndication->getId()], null, null, $scope);

        self::assertSame(1, $row->totalIndication);
    }

    public function testReturnsEmptyRowForEmptyHospitalScope(): void
    {
        self::bootKernel();

        $query = self::getContainer()->get(IndicationDashboardMetricsQuery::class);
        $row = $query->fetch([1], null, null, new StatisticsScopeCriteria([]));

        self::assertSame(0, $row->totalIndication);
        self::assertSame(0, $row->totalBaseline);
        self::assertNull($row->medianAgeIndication);
        self::assertNull($row->medianAgeBaseline);
    }

    public function testMeanTransportUsesPreciseTimestampMinutes(): void
    {
        self::bootKernel();

        $user = UserFactory::createOne(['username' => 'indication-transport-'.bin2hex(random_bytes(4))]);
        $state = StateFactory::createOne(['name' => 'IndicationTransportState']);
        $dispatchArea = DispatchAreaFactory::createOne(['name' => 'IndicationTransportDispatch', 'state' => $state]);
        $hospital = HospitalFactory::createOne([
            'name' => 'IndicationTransportHospital',
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'tier' => HospitalTier::FULL,
            'location' => HospitalLocation::URBAN,
        ]);

        SpecialityFactory::createOne(['name' => 'IndicationTransportSpec']);
        DepartmentFactory::createOne(['name' => 'IndicationTransportDept']);
        AssignmentFactory::createOne(['name' => 'IndicationTransportAssign']);
        IndicationRawFactory::createOne(['name' => 'IndicationTransportRaw', 'code' => 912_351]);

        $targetIndication = IndicationNormalizedFactory::createOne(['name' => 'Transport Target']);
        $otherIndication = IndicationNormalizedFactory::createOne(['name' => 'Transport Other']);

        $import = ImportFactory::createOne(['name' => 'IndicationTransportImport', 'hospital' => $hospital, 'createdBy' => $user]);

        foreach (PreciseTransportTimeScenarios::allocations() as $times) {
            AllocationFactory::createOne([
                'import' => $import,
                'hospital' => $hospital,
                'state' => $state,
                'dispatchArea' => $dispatchArea,
                'indicationNormalized' => $targetIndication,
                'createdAt' => $times['createdAt'],
                'arrivalAt' => $times['arrivalAt'],
            ]);
        }

        AllocationFactory::createMany(2, [
            'import' => $import,
            'hospital' => $hospital,
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'indicationNormalized' => $otherIndication,
            'createdAt' => new \DateTimeImmutable('2026-03-02 10:00:00'),
            'arrivalAt' => new \DateTimeImmutable('2026-03-02 10:20:00'),
        ]);

        self::getContainer()->get(AllocationStatsProjectionRebuildInterface::class)->rebuildForImport($import->getId());

        $scope = new StatisticsScopeCriteria([$hospital->getId()]);
        $row = self::getContainer()->get(IndicationDashboardMetricsQuery::class)
            ->fetch([$targetIndication->getId()], null, null, $scope);

        self::assertEqualsWithDelta(
            PreciseTransportTimeScenarios::PRECISE_MEAN_MINUTES,
            $row->meanTransportMinutesIndication,
            0.001,
        );
        self::assertNotEquals(
            PreciseTransportTimeScenarios::ROUNDED_MINUTES_MEDIAN,
            $row->meanTransportMinutesIndication,
        );
        self::assertSame(20.0, $row->meanTransportMinutesBaseline);
    }

    public function testCountsSubjectAndBaselineForSpecialityColumn(): void
    {
        self::bootKernel();

        $user = UserFactory::createOne(['username' => 'speciality-metrics-'.bin2hex(random_bytes(4))]);
        $state = StateFactory::createOne(['name' => 'SpecialityMetricsState']);
        $dispatchArea = DispatchAreaFactory::createOne(['name' => 'SpecialityMetricsDispatch', 'state' => $state]);
        $hospital = HospitalFactory::createOne([
            'name' => 'SpecialityMetricsHospital',
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'tier' => HospitalTier::FULL,
            'location' => HospitalLocation::URBAN,
        ]);

        $targetSpeciality = SpecialityFactory::createOne(['name' => 'Cardiology Target']);
        $otherSpeciality = SpecialityFactory::createOne(['name' => 'Other Speciality']);
        DepartmentFactory::createOne(['name' => 'SpecialityMetricsDept']);
        AssignmentFactory::createOne(['name' => 'SpecialityMetricsAssign']);
        IndicationRawFactory::createOne(['name' => 'SpecialityMetricsRaw', 'code' => 912_381]);
        $indication = IndicationNormalizedFactory::createOne(['name' => 'Speciality Metrics Indication']);

        $import = ImportFactory::createOne(['name' => 'SpecialityMetricsImport', 'hospital' => $hospital, 'createdBy' => $user]);
        AllocationFactory::createMany(3, [
            'import' => $import,
            'hospital' => $hospital,
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'speciality' => $targetSpeciality,
            'indicationNormalized' => $indication,
            'createdAt' => new \DateTimeImmutable('2026-03-01 10:00:00'),
            'arrivalAt' => new \DateTimeImmutable('2026-03-01 10:20:00'),
        ]);
        AllocationFactory::createMany(7, [
            'import' => $import,
            'hospital' => $hospital,
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'speciality' => $otherSpeciality,
            'indicationNormalized' => $indication,
            'createdAt' => new \DateTimeImmutable('2026-03-02 10:00:00'),
            'arrivalAt' => new \DateTimeImmutable('2026-03-02 10:20:00'),
        ]);

        self::getContainer()->get(AllocationStatsProjectionRebuildInterface::class)->rebuildForImport($import->getId());

        $scope = new StatisticsScopeCriteria([$hospital->getId()]);
        $row = self::getContainer()->get(IndicationDashboardMetricsQuery::class)->fetch(
            \App\Statistics\Application\Insights\InsightPopulationFilter::of('speciality_id', [$targetSpeciality->getId()]),
            null,
            null,
            $scope,
        );

        self::assertSame(3, $row->totalIndication);
        self::assertSame(7, $row->totalBaseline);
    }

    /**
     * #1041: the drawer narrows the subject and the baseline alike. Target: 3 emergency, 2 inpatient. Other cases
     * (the baseline): 4 emergency, 6 inpatient. With "emergency": 3 against 4 instead of 5 against 10.
     */
    public function testTheDrawerNarrowsSubjectAndBaseline(): void
    {
        self::bootKernel();

        $user = UserFactory::createOne(['username' => 'indication-metrics-drawer-'.bin2hex(random_bytes(4))]);
        $state = StateFactory::createOne(['name' => 'IndicationMetricsDrawerState']);
        $dispatchArea = DispatchAreaFactory::createOne(['name' => 'IndicationMetricsDrawerDispatch', 'state' => $state]);
        $hospital = HospitalFactory::createOne(['name' => 'IndicationMetricsDrawerHospital', 'state' => $state, 'dispatchArea' => $dispatchArea]);
        SpecialityFactory::createOne(['name' => 'IndicationMetricsDrawerSpec']);
        DepartmentFactory::createOne(['name' => 'IndicationMetricsDrawerDept']);
        AssignmentFactory::createOne(['name' => 'IndicationMetricsDrawerAssign']);
        IndicationRawFactory::createOne(['name' => 'IndicationMetricsDrawerRaw', 'code' => 912_431]);
        $import = ImportFactory::createOne(['name' => 'IndicationMetricsDrawerImport', 'hospital' => $hospital, 'createdBy' => $user]);
        $cases = static function (int $count, object $indication, AllocationUrgency $urgency) use ($import, $hospital, $state, $dispatchArea): void {
            if (0 === $count) {
                return;
            }
            AllocationFactory::createMany($count, [
                'import' => $import,
                'hospital' => $hospital,
                'state' => $state,
                'dispatchArea' => $dispatchArea,
                'urgency' => $urgency,
                'indicationNormalized' => $indication,
                'createdAt' => new \DateTimeImmutable('2026-03-10 10:00:00'),
                'arrivalAt' => new \DateTimeImmutable('2026-03-10 10:20:00'),
            ]);
        };
        $target = IndicationNormalizedFactory::createOne(['name' => 'Drawer Target']);
        $other = IndicationNormalizedFactory::createOne(['name' => 'Drawer Other']);
        $cases(3, $target, AllocationUrgency::EMERGENCY);
        $cases(2, $target, AllocationUrgency::INPATIENT);
        $cases(4, $other, AllocationUrgency::EMERGENCY);
        $cases(6, $other, AllocationUrgency::INPATIENT);
        self::getContainer()->get(AllocationStatsProjectionRebuildInterface::class)->rebuildForImport($import->getId());

        $query = self::getContainer()->get(IndicationDashboardMetricsQuery::class);
        $fetch = static fn (?StatisticsDrawerFilter $drawer) => $query->fetch(
            [$target->getId()],
            new \DateTimeImmutable('2026-03-01 00:00:00'),
            new \DateTimeImmutable('2026-04-01 00:00:00'),
            new StatisticsScopeCriteria([$hospital->getId()]),
            $drawer,
        );

        $unfiltered = $fetch(null);
        self::assertSame([5, 10], [$unfiltered->totalIndication, $unfiltered->totalBaseline]);

        $filtered = $fetch(new StatisticsDrawerFilter(urgency: AllocationStatsUrgencyProjectionCode::Emergency->value));
        self::assertSame([3, 4], [$filtered->totalIndication, $filtered->totalBaseline]);
    }
}
