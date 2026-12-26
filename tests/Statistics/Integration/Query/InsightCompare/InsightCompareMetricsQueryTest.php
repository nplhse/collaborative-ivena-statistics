<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\Query\InsightCompare;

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
use App\Statistics\Application\DTO\StatisticsPeriodBounds;
use App\Statistics\Application\DTO\StatisticsScopeCriteria;
use App\Statistics\Application\Mapping\AllocationStatsUrgencyProjectionCode;
use App\Statistics\Application\StatisticsPeriodResolver;
use App\Statistics\Infrastructure\Query\InsightCompare\InsightCompareMetricsQuery;
use App\Statistics\Infrastructure\Query\InsightCompare\InsightCompareSliceQuery;
use App\Tests\Statistics\Support\InsertsProjectionRowsTrait;
use App\Tests\Statistics\Support\PreciseTransportTimeScenarios;
use App\User\Domain\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class InsightCompareMetricsQueryTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use InsertsProjectionRowsTrait;

    public function testCountsTwoIndicationsInOneScan(): void
    {
        self::mockTime('2026-05-15 10:00:00');
        self::bootKernel();

        $user = UserFactory::createOne(['username' => 'indication-compare-'.bin2hex(random_bytes(4))]);
        $state = StateFactory::createOne(['name' => 'InsightCompareState']);
        $dispatchArea = DispatchAreaFactory::createOne(['name' => 'InsightCompareDispatch', 'state' => $state]);
        $hospital = HospitalFactory::createOne([
            'name' => 'InsightCompareHospital',
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'tier' => HospitalTier::FULL,
            'location' => HospitalLocation::URBAN,
        ]);

        SpecialityFactory::createOne(['name' => 'InsightCompareSpec']);
        DepartmentFactory::createOne(['name' => 'InsightCompareDept']);
        AssignmentFactory::createOne(['name' => 'InsightCompareAssign']);
        IndicationRawFactory::createOne(['name' => 'InsightCompareRaw', 'code' => 912_360]);

        $indicationA = IndicationNormalizedFactory::createOne(['name' => 'Compare A']);
        $indicationB = IndicationNormalizedFactory::createOne(['name' => 'Compare B']);

        $import = ImportFactory::createOne(['name' => 'InsightCompareImport', 'hospital' => $hospital, 'createdBy' => $user]);

        AllocationFactory::createMany(4, [
            'import' => $import,
            'hospital' => $hospital,
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'gender' => AllocationGender::MALE,
            'urgency' => AllocationUrgency::EMERGENCY,
            'isWithPhysician' => true,
            'indicationNormalized' => $indicationA,
            'isShock' => true,
            'isPregnant' => false,
            'isWorkAccident' => true,
            'createdAt' => new \DateTimeImmutable('2026-05-01 10:00:00'),
            'arrivalAt' => new \DateTimeImmutable('2026-05-01 10:20:00'),
        ]);

        AllocationFactory::createMany(2, [
            'import' => $import,
            'hospital' => $hospital,
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'gender' => AllocationGender::FEMALE,
            'urgency' => AllocationUrgency::INPATIENT,
            'indicationNormalized' => $indicationB,
            'isShock' => true,
            'isPregnant' => true,
            'isWorkAccident' => false,
            'createdAt' => new \DateTimeImmutable('2026-05-02 11:00:00'),
            'arrivalAt' => new \DateTimeImmutable('2026-05-02 11:20:00'),
        ]);

        self::getContainer()->get(AllocationStatsProjectionRebuildInterface::class)->rebuildForImport($import->getId());

        $filter = new StatisticsFilter(StatisticsFilterScope::Hospital, $hospital->getId(), null, StatisticsFilterPeriod::Last12Months);
        $bounds = StatisticsPeriodResolver::resolve($filter);
        $scope = new StatisticsScopeCriteria([$hospital->getId()]);

        $result = self::getContainer()->get(InsightCompareMetricsQuery::class)->fetch(
            [$indicationA->getId()],
            [$indicationB->getId()],
            $scope,
            $bounds,
            $scope,
            $bounds,
        );

        self::assertSame(4, $result->sideA->total);
        self::assertSame(2, $result->sideB->total);
        self::assertSame(4, $result->sideA->withPhysician);
        self::assertSame(4, $result->sideA->male);
        self::assertSame(2, $result->sideB->female);
        self::assertSame([4, 0, 4], [$result->sideA->shock, $result->sideA->pregnant, $result->sideA->workAccident]);
        self::assertSame([2, 2, 0], [$result->sideB->shock, $result->sideB->pregnant, $result->sideB->workAccident]);
    }

    public function testReturnsEmptyAggregationForEmptyHospitalScope(): void
    {
        self::bootKernel();

        $result = self::getContainer()->get(InsightCompareMetricsQuery::class)->fetch(
            [1],
            [2],
            new StatisticsScopeCriteria([]),
            new StatisticsPeriodBounds(null),
            new StatisticsScopeCriteria([]),
            new StatisticsPeriodBounds(null),
        );

        self::assertSame(0, $result->sideA->total);
        self::assertSame(0, $result->sideB->total);
    }

    public function testAggregatesGroupIndicationIds(): void
    {
        self::mockTime('2026-05-15 10:00:00');
        self::bootKernel();

        $user = UserFactory::createOne(['username' => 'indication-compare-group-'.bin2hex(random_bytes(4))]);
        $state = StateFactory::createOne(['name' => 'InsightCompareGroupState']);
        $dispatchArea = DispatchAreaFactory::createOne(['name' => 'InsightCompareGroupDispatch', 'state' => $state]);
        $hospital = HospitalFactory::createOne([
            'name' => 'InsightCompareGroupHospital',
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'tier' => HospitalTier::FULL,
            'location' => HospitalLocation::URBAN,
        ]);

        SpecialityFactory::createOne(['name' => 'InsightCompareGroupSpec']);
        DepartmentFactory::createOne(['name' => 'InsightCompareGroupDept']);
        AssignmentFactory::createOne(['name' => 'InsightCompareGroupAssign']);
        IndicationRawFactory::createOne(['name' => 'InsightCompareGroupRaw', 'code' => 912_362]);

        $indicationA = IndicationNormalizedFactory::createOne(['name' => 'Group Member A']);
        $indicationB = IndicationNormalizedFactory::createOne(['name' => 'Group Member B']);
        $indicationC = IndicationNormalizedFactory::createOne(['name' => 'Single Compare C']);

        $import = ImportFactory::createOne(['name' => 'InsightCompareGroupImport', 'hospital' => $hospital, 'createdBy' => $user]);

        AllocationFactory::createMany(3, [
            'import' => $import,
            'hospital' => $hospital,
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'indicationNormalized' => $indicationA,
            'createdAt' => new \DateTimeImmutable('2026-05-01 10:00:00'),
            'arrivalAt' => new \DateTimeImmutable('2026-05-01 10:20:00'),
        ]);

        AllocationFactory::createMany(2, [
            'import' => $import,
            'hospital' => $hospital,
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'indicationNormalized' => $indicationB,
            'createdAt' => new \DateTimeImmutable('2026-05-02 11:00:00'),
            'arrivalAt' => new \DateTimeImmutable('2026-05-02 11:20:00'),
        ]);

        AllocationFactory::createMany(5, [
            'import' => $import,
            'hospital' => $hospital,
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'indicationNormalized' => $indicationC,
            'createdAt' => new \DateTimeImmutable('2026-05-03 12:00:00'),
            'arrivalAt' => new \DateTimeImmutable('2026-05-03 12:20:00'),
        ]);

        self::getContainer()->get(AllocationStatsProjectionRebuildInterface::class)->rebuildForImport($import->getId());

        $filter = new StatisticsFilter(StatisticsFilterScope::Hospital, $hospital->getId(), null, StatisticsFilterPeriod::Last12Months);
        $bounds = StatisticsPeriodResolver::resolve($filter);
        $scope = new StatisticsScopeCriteria([$hospital->getId()]);

        $groupIds = [$indicationA->getId(), $indicationB->getId()];
        $result = self::getContainer()->get(InsightCompareMetricsQuery::class)->fetch(
            $groupIds,
            [$indicationC->getId()],
            $scope,
            $bounds,
            $scope,
            $bounds,
        );

        self::assertSame(5, $result->sideA->total);
        self::assertSame(5, $result->sideB->total);
    }

    public function testMeanTransportUsesPreciseTimestampMinutes(): void
    {
        self::bootKernel();

        $user = UserFactory::createOne(['username' => 'indication-compare-transport-'.bin2hex(random_bytes(4))]);
        $state = StateFactory::createOne(['name' => 'InsightCompareTransportState']);
        $dispatchArea = DispatchAreaFactory::createOne(['name' => 'InsightCompareTransportDispatch', 'state' => $state]);
        $hospital = HospitalFactory::createOne([
            'name' => 'InsightCompareTransportHospital',
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'tier' => HospitalTier::FULL,
            'location' => HospitalLocation::URBAN,
        ]);

        SpecialityFactory::createOne(['name' => 'InsightCompareTransportSpec']);
        DepartmentFactory::createOne(['name' => 'InsightCompareTransportDept']);
        AssignmentFactory::createOne(['name' => 'InsightCompareTransportAssign']);
        IndicationRawFactory::createOne(['name' => 'InsightCompareTransportRaw', 'code' => 912_361]);

        $indicationA = IndicationNormalizedFactory::createOne(['name' => 'Compare Transport A']);
        $indicationB = IndicationNormalizedFactory::createOne(['name' => 'Compare Transport B']);

        $import = ImportFactory::createOne(['name' => 'InsightCompareTransportImport', 'hospital' => $hospital, 'createdBy' => $user]);

        foreach (PreciseTransportTimeScenarios::allocations() as $times) {
            AllocationFactory::createOne([
                'import' => $import,
                'hospital' => $hospital,
                'state' => $state,
                'dispatchArea' => $dispatchArea,
                'indicationNormalized' => $indicationA,
                'createdAt' => $times['createdAt'],
                'arrivalAt' => $times['arrivalAt'],
            ]);
        }

        AllocationFactory::createMany(2, [
            'import' => $import,
            'hospital' => $hospital,
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'indicationNormalized' => $indicationB,
            'createdAt' => new \DateTimeImmutable('2026-05-02 11:00:00'),
            'arrivalAt' => new \DateTimeImmutable('2026-05-02 11:20:00'),
        ]);

        self::getContainer()->get(AllocationStatsProjectionRebuildInterface::class)->rebuildForImport($import->getId());

        $scope = new StatisticsScopeCriteria([$hospital->getId()]);
        $result = self::getContainer()->get(InsightCompareMetricsQuery::class)->fetch(
            [$indicationA->getId()],
            [$indicationB->getId()],
            $scope,
            new StatisticsPeriodBounds(null),
            $scope,
            new StatisticsPeriodBounds(null),
        );

        self::assertEqualsWithDelta(
            PreciseTransportTimeScenarios::PRECISE_MEAN_MINUTES,
            $result->sideA->meanTransportMinutes,
            0.001,
        );
        self::assertNotEquals(
            PreciseTransportTimeScenarios::ROUNDED_MINUTES_MEDIAN,
            $result->sideA->meanTransportMinutes,
        );
        self::assertSame(20.0, $result->sideB->meanTransportMinutes);
    }

    public function testCountsSeparatePeriodWindowsPerSide(): void
    {
        self::bootKernel();

        $user = UserFactory::createOne(['username' => 'indication-compare-periods-'.bin2hex(random_bytes(4))]);
        $state = StateFactory::createOne(['name' => 'InsightComparePeriodState']);
        $dispatchArea = DispatchAreaFactory::createOne(['name' => 'InsightComparePeriodDispatch', 'state' => $state]);
        $hospital = HospitalFactory::createOne([
            'name' => 'InsightComparePeriodHospital',
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'tier' => HospitalTier::FULL,
            'location' => HospitalLocation::URBAN,
        ]);

        SpecialityFactory::createOne(['name' => 'InsightComparePeriodSpec']);
        DepartmentFactory::createOne(['name' => 'InsightComparePeriodDept']);
        AssignmentFactory::createOne(['name' => 'InsightComparePeriodAssign']);
        IndicationRawFactory::createOne(['name' => 'InsightComparePeriodRaw', 'code' => 912_365]);

        $indicationA = IndicationNormalizedFactory::createOne(['name' => 'Period A']);
        $indicationB = IndicationNormalizedFactory::createOne(['name' => 'Period B']);
        $import = ImportFactory::createOne(['name' => 'InsightComparePeriodImport', 'hospital' => $hospital, 'createdBy' => $user]);

        AllocationFactory::createMany(5, [
            'import' => $import,
            'hospital' => $hospital,
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'indicationNormalized' => $indicationA,
            'createdAt' => new \DateTimeImmutable('2026-03-01 10:00:00'),
            'arrivalAt' => new \DateTimeImmutable('2026-03-01 10:20:00'),
        ]);
        AllocationFactory::createMany(2, [
            'import' => $import,
            'hospital' => $hospital,
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'indicationNormalized' => $indicationB,
            'createdAt' => new \DateTimeImmutable('2025-03-01 10:00:00'),
            'arrivalAt' => new \DateTimeImmutable('2025-03-01 10:20:00'),
        ]);
        self::getContainer()->get(AllocationStatsProjectionRebuildInterface::class)->rebuildForImport($import->getId());

        $scope = new StatisticsScopeCriteria([$hospital->getId()]);
        $periodA = StatisticsPeriodResolver::resolve(new StatisticsFilter(
            StatisticsFilterScope::Hospital,
            $hospital->getId(),
            null,
            StatisticsFilterPeriod::Year,
            2026,
        ));
        $periodB = StatisticsPeriodResolver::resolve(new StatisticsFilter(
            StatisticsFilterScope::Hospital,
            $hospital->getId(),
            null,
            StatisticsFilterPeriod::Year,
            2025,
        ));

        $result = self::getContainer()->get(InsightCompareMetricsQuery::class)->fetch(
            [$indicationA->getId()],
            [$indicationB->getId()],
            $scope,
            $periodA,
            $scope,
            $periodB,
        );

        self::assertSame(5, $result->sideA->total);
        self::assertSame(2, $result->sideB->total);
    }

    /**
     * Each side has its own hospital scope (the compare page can change the scope of side B only). Hospital 101 has
     * 3 cases of the indication, 102 has 2 and 103 has 1.
     */
    public function testCountsSeparateHospitalScopesPerSide(): void
    {
        self::bootKernel();

        $indication = IndicationNormalizedFactory::createOne(['name' => 'Scope Per Side']);
        foreach ([101, 101, 101, 102, 102, 103] as $day => $hospitalId) {
            $this->insertProjectionRow(\sprintf('2026-03-%02d 10:00:00', $day + 2), [
                'hospital_id' => $hospitalId,
                'indication_normalized_id' => $indication->getId(),
            ]);
        }
        $period = new StatisticsPeriodBounds(new \DateTimeImmutable('2026-03-01 00:00:00'), new \DateTimeImmutable('2026-04-01 00:00:00'));
        $query = self::getContainer()->get(InsightCompareMetricsQuery::class);

        $result = $query->fetch([$indication->getId()], [$indication->getId()], new StatisticsScopeCriteria([101]), $period, new StatisticsScopeCriteria([102, 103]), $period);
        self::assertSame([3, 3], [$result->sideA->total, $result->sideB->total]);

        $result = $query->fetch([$indication->getId()], [$indication->getId()], new StatisticsScopeCriteria([102]), $period, new StatisticsScopeCriteria([103]), $period);
        self::assertSame([2, 1], [$result->sideA->total, $result->sideB->total]);
    }

    /**
     * #1041: one drawer filter for both sides. A: 3 emergency, 1 inpatient. B: 1 emergency, 2 inpatient.
     * With "emergency": 3 against 1 instead of 4 against 3.
     */
    public function testTheDrawerNarrowsBothSides(): void
    {
        self::bootKernel();

        $user = UserFactory::createOne(['username' => 'insight-compare-drawer-'.bin2hex(random_bytes(4))]);
        $state = StateFactory::createOne(['name' => 'InsightCompareDrawerState']);
        $dispatchArea = DispatchAreaFactory::createOne(['name' => 'InsightCompareDrawerDispatch', 'state' => $state]);
        $hospital = HospitalFactory::createOne(['name' => 'InsightCompareDrawerHospital', 'state' => $state, 'dispatchArea' => $dispatchArea]);
        SpecialityFactory::createOne(['name' => 'InsightCompareDrawerSpec']);
        DepartmentFactory::createOne(['name' => 'InsightCompareDrawerDept']);
        AssignmentFactory::createOne(['name' => 'InsightCompareDrawerAssign']);
        IndicationRawFactory::createOne(['name' => 'InsightCompareDrawerRaw', 'code' => 912_432]);
        $import = ImportFactory::createOne(['name' => 'InsightCompareDrawerImport', 'hospital' => $hospital, 'createdBy' => $user]);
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
        $indicationA = IndicationNormalizedFactory::createOne(['name' => 'Compare Drawer A']);
        $indicationB = IndicationNormalizedFactory::createOne(['name' => 'Compare Drawer B']);
        $cases(3, $indicationA, AllocationUrgency::EMERGENCY);
        $cases(1, $indicationA, AllocationUrgency::INPATIENT);
        $cases(1, $indicationB, AllocationUrgency::EMERGENCY);
        $cases(2, $indicationB, AllocationUrgency::INPATIENT);
        self::getContainer()->get(AllocationStatsProjectionRebuildInterface::class)->rebuildForImport($import->getId());

        $scope = new StatisticsScopeCriteria([$hospital->getId()]);
        $period = new StatisticsPeriodBounds(new \DateTimeImmutable('2026-03-01 00:00:00'), new \DateTimeImmutable('2026-04-01 00:00:00'));
        $query = self::getContainer()->get(InsightCompareMetricsQuery::class);
        $fetch = static fn (?StatisticsDrawerFilter $drawer) => $query->fetch(
            [$indicationA->getId()],
            [$indicationB->getId()],
            $scope,
            $period,
            $scope,
            $period,
            $drawer,
        );

        $unfiltered = $fetch(null);
        self::assertSame([4, 3], [$unfiltered->sideA->total, $unfiltered->sideB->total]);

        $filtered = $fetch(new StatisticsDrawerFilter(urgency: AllocationStatsUrgencyProjectionCode::Emergency->value));
        self::assertSame([3, 1], [$filtered->sideA->total, $filtered->sideB->total]);

        // The slice (distributions, heatmaps, time series) uses the same filter: the gender buckets add up to the totals.
        $slice = self::getContainer()->get(InsightCompareSliceQuery::class);
        $genderTotals = static function (?StatisticsDrawerFilter $drawer) use ($slice, $indicationA, $indicationB, $scope, $period): array {
            $totals = [0, 0];
            foreach ($slice->fetch([$indicationA->getId()], [$indicationB->getId()], $scope, $period, $scope, $period, $drawer) as $row) {
                if ('gender' === $row->dimension) {
                    $totals[0] += $row->sideACount;
                    $totals[1] += $row->sideBCount;
                }
            }

            return $totals;
        };
        self::assertSame([4, 3], $genderTotals(null));
        self::assertSame([3, 1], $genderTotals(new StatisticsDrawerFilter(urgency: AllocationStatsUrgencyProjectionCode::Emergency->value)));
    }
}
