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
use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\Application\DTO\StatisticsFilterPeriod;
use App\Statistics\Application\DTO\StatisticsFilterScope;
use App\Statistics\Application\DTO\StatisticsScopeCriteria;
use App\Statistics\Application\StatisticsPeriodResolver;
use App\Statistics\Application\TimeSeries\TimeSeriesGrain;
use App\Statistics\Infrastructure\Query\IndicationDashboard\IndicationDashboardSliceQuery;
use App\Tests\Statistics\Support\PreciseTransportTimeScenarios;
use App\User\Domain\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

#[ResetDatabase]
final class IndicationDashboardSliceQueryTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use Factories;

    public function testAggregatesAllSliceDimensionsInOneQuery(): void
    {
        self::mockTime('2026-05-15 10:00:00');
        self::bootKernel();

        $user = UserFactory::createOne(['username' => 'indication-slice-'.bin2hex(random_bytes(4))]);
        $state = StateFactory::createOne(['name' => 'IndicationSliceState']);
        $dispatchArea = DispatchAreaFactory::createOne(['name' => 'IndicationSliceDispatch', 'state' => $state]);
        $hospital = HospitalFactory::createOne([
            'name' => 'IndicationSliceHospital',
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'tier' => HospitalTier::FULL,
            'location' => HospitalLocation::URBAN,
        ]);

        SpecialityFactory::createOne(['name' => 'IndicationSliceSpec']);
        DepartmentFactory::createOne(['name' => 'IndicationSliceDept']);
        AssignmentFactory::createOne(['name' => 'IndicationSliceAssign']);
        IndicationRawFactory::createOne(['name' => 'IndicationSliceRaw', 'code' => 912_350]);

        $targetIndication = IndicationNormalizedFactory::createOne(['name' => 'Slice Target']);
        $otherIndication = IndicationNormalizedFactory::createOne(['name' => 'Slice Other']);

        $import = ImportFactory::createOne(['name' => 'IndicationSliceImport', 'hospital' => $hospital, 'createdBy' => $user]);

        AllocationFactory::createMany(3, [
            'import' => $import,
            'hospital' => $hospital,
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'gender' => AllocationGender::MALE,
            'urgency' => AllocationUrgency::EMERGENCY,
            'age' => 85,
            'indicationNormalized' => $targetIndication,
            'createdAt' => new \DateTimeImmutable('2026-03-01 02:00:00'),
            'arrivalAt' => new \DateTimeImmutable('2026-03-01 02:30:00'),
        ]);

        AllocationFactory::createMany(2, [
            'import' => $import,
            'hospital' => $hospital,
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'gender' => AllocationGender::FEMALE,
            'urgency' => AllocationUrgency::INPATIENT,
            'age' => 40,
            'indicationNormalized' => $targetIndication,
            'createdAt' => new \DateTimeImmutable('2026-03-02 10:00:00'),
            'arrivalAt' => new \DateTimeImmutable('2026-03-02 10:20:00'),
        ]);

        AllocationFactory::createMany(7, [
            'import' => $import,
            'hospital' => $hospital,
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'gender' => AllocationGender::MALE,
            'indicationNormalized' => $otherIndication,
            'createdAt' => new \DateTimeImmutable('2026-04-01 12:00:00'),
            'arrivalAt' => new \DateTimeImmutable('2026-04-01 12:15:00'),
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

        $slice = self::getContainer()->get(IndicationDashboardSliceQuery::class)
            ->fetch([$targetIndication->getId()], $bounds->from, $bounds->toExclusive, $scope);

        // Only the 5 allocations of the target indication count: 3 male aged 85 on Sunday 02:00 with 30 minutes,
        // 2 female aged 40 on Monday 10:00 with 20 minutes.
        self::assertSame(3, $slice->genderCounts['male']);
        self::assertSame(2, $slice->genderCounts['female']);
        self::assertSame([['year' => 2026, 'month' => 3, 'count' => 5]], $slice->monthlyRows);
        $ageGroups = $slice->ageGroupCounts;
        ksort($ageGroups);
        self::assertSame(['40_49' => 2, '80_89' => 3], $ageGroups);
        // Weekday is ISO (7 = Sunday). Day time: 1 night, 2 morning; shift: 1 night shift, 2 early shift.
        self::assertEqualsCanonicalizing([
            ['weekday' => 7, 'dayTimeBucketCode' => 1, 'count' => 3],
            ['weekday' => 1, 'dayTimeBucketCode' => 2, 'count' => 2],
        ], $slice->dayTimeHeatmapCells);
        self::assertEqualsCanonicalizing([
            ['weekday' => 7, 'shiftBucketCode' => 1, 'count' => 3],
            ['weekday' => 1, 'shiftBucketCode' => 2, 'count' => 2],
        ], $slice->shiftHeatmapCells);
        $transportBuckets = $slice->transportTimeBucketCounts;
        ksort($transportBuckets);
        self::assertSame(['20_30' => 2, '30_40' => 3], $transportBuckets);
    }

    public function testReturnsEmptySliceForEmptyHospitalScope(): void
    {
        self::bootKernel();

        $slice = self::getContainer()->get(IndicationDashboardSliceQuery::class)
            ->fetch([1], null, null, new StatisticsScopeCriteria([]));

        self::assertSame(['male' => 0, 'female' => 0, 'other' => 0, 'unknown' => 0], $slice->genderCounts);
        self::assertSame([], $slice->monthlyRows);
        self::assertSame([], $slice->ageGroupCounts);
        self::assertSame([], $slice->transportTimeBucketCounts);
        self::assertSame([], $slice->dayTimeHeatmapCells);
        self::assertSame([], $slice->shiftHeatmapCells);
    }

    public function testTransportTimeBucketsStillUseRoundedProjectionMinutes(): void
    {
        self::bootKernel();

        $user = UserFactory::createOne(['username' => 'indication-bucket-'.bin2hex(random_bytes(4))]);
        $state = StateFactory::createOne(['name' => 'IndicationBucketState']);
        $dispatchArea = DispatchAreaFactory::createOne(['name' => 'IndicationBucketDispatch', 'state' => $state]);
        $hospital = HospitalFactory::createOne([
            'name' => 'IndicationBucketHospital',
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'tier' => HospitalTier::FULL,
            'location' => HospitalLocation::URBAN,
        ]);

        SpecialityFactory::createOne(['name' => 'IndicationBucketSpec']);
        DepartmentFactory::createOne(['name' => 'IndicationBucketDept']);
        AssignmentFactory::createOne(['name' => 'IndicationBucketAssign']);
        IndicationRawFactory::createOne(['name' => 'IndicationBucketRaw', 'code' => 912_353]);

        $targetIndication = IndicationNormalizedFactory::createOne(['name' => 'Bucket Target']);

        $import = ImportFactory::createOne(['name' => 'IndicationBucketImport', 'hospital' => $hospital, 'createdBy' => $user]);
        $times = PreciseTransportTimeScenarios::subTenMinuteRoundedToTenBucket();

        AllocationFactory::createOne([
            'import' => $import,
            'hospital' => $hospital,
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'indicationNormalized' => $targetIndication,
            'createdAt' => $times['createdAt'],
            'arrivalAt' => $times['arrivalAt'],
        ]);

        self::getContainer()->get(AllocationStatsProjectionRebuildInterface::class)->rebuildForImport($import->getId());

        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        self::assertSame(10, (int) $connection->fetchOne(
            'SELECT transport_time_minutes FROM allocation_stats_projection WHERE indication_normalized_id = :id',
            ['id' => $targetIndication->getId()],
        ));

        $scope = new StatisticsScopeCriteria([$hospital->getId()]);
        $slice = self::getContainer()->get(IndicationDashboardSliceQuery::class)
            ->fetch([$targetIndication->getId()], null, null, $scope);

        self::assertSame(0, $slice->transportTimeBucketCounts['under_10'] ?? 0);
        self::assertSame(1, $slice->transportTimeBucketCounts['10_20'] ?? 0);
    }

    public function testDayGrainReturnsSortedDailyRows(): void
    {
        self::bootKernel();

        $user = UserFactory::createOne(['username' => 'indication-day-'.bin2hex(random_bytes(4))]);
        $state = StateFactory::createOne(['name' => 'IndicationDayState']);
        $dispatchArea = DispatchAreaFactory::createOne(['name' => 'IndicationDayDispatch', 'state' => $state]);
        $hospital = HospitalFactory::createOne([
            'name' => 'IndicationDayHospital',
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'tier' => HospitalTier::FULL,
            'location' => HospitalLocation::URBAN,
        ]);

        SpecialityFactory::createOne(['name' => 'IndicationDaySpec']);
        DepartmentFactory::createOne(['name' => 'IndicationDayDept']);
        AssignmentFactory::createOne(['name' => 'IndicationDayAssign']);
        IndicationRawFactory::createOne(['name' => 'IndicationDayRaw', 'code' => 912_354]);
        $targetIndication = IndicationNormalizedFactory::createOne(['name' => 'Day Target']);
        $import = ImportFactory::createOne(['name' => 'IndicationDayImport', 'hospital' => $hospital, 'createdBy' => $user]);

        AllocationFactory::createOne([
            'import' => $import,
            'hospital' => $hospital,
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'indicationNormalized' => $targetIndication,
            'createdAt' => new \DateTimeImmutable('2025-06-15 10:00:00'),
            'arrivalAt' => new \DateTimeImmutable('2025-06-15 10:30:00'),
        ]);
        AllocationFactory::createOne([
            'import' => $import,
            'hospital' => $hospital,
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'indicationNormalized' => $targetIndication,
            'createdAt' => new \DateTimeImmutable('2025-06-02 08:00:00'),
            'arrivalAt' => new \DateTimeImmutable('2025-06-02 08:20:00'),
        ]);
        AllocationFactory::createOne([
            'import' => $import,
            'hospital' => $hospital,
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'indicationNormalized' => $targetIndication,
            'createdAt' => new \DateTimeImmutable('2025-05-01 08:00:00'),
            'arrivalAt' => new \DateTimeImmutable('2025-05-01 08:20:00'),
        ]);

        self::getContainer()->get(AllocationStatsProjectionRebuildInterface::class)->rebuildForImport($import->getId());

        $filter = new StatisticsFilter(
            StatisticsFilterScope::Hospital,
            $hospital->getId(),
            null,
            StatisticsFilterPeriod::Month,
            2025,
            6,
        );
        $bounds = StatisticsPeriodResolver::resolve($filter);
        $scope = new StatisticsScopeCriteria([$hospital->getId()]);

        $slice = self::getContainer()->get(IndicationDashboardSliceQuery::class)
            ->fetch(
                [$targetIndication->getId()],
                $bounds->from,
                $bounds->toExclusive,
                $scope,
                TimeSeriesGrain::Day,
            );

        self::assertSame(
            [
                ['year' => 2025, 'month' => 6, 'day' => 2, 'count' => 1],
                ['year' => 2025, 'month' => 6, 'day' => 15, 'count' => 1],
            ],
            $slice->monthlyRows,
        );
    }
}
