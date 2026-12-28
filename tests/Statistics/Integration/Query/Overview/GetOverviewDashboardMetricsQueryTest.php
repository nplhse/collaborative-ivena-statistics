<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\Query\Overview;

use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Domain\Entity\Infection;
use App\Allocation\Domain\Enum\AllocationGender;
use App\Allocation\Domain\Enum\AllocationTransportType;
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
use App\Allocation\Infrastructure\Factory\SecondaryTransportFactory;
use App\Allocation\Infrastructure\Factory\SpecialityFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Statistics\Application\Contract\AllocationStatsProjectionRebuildInterface;
use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\Application\DTO\StatisticsFilterPeriod;
use App\Statistics\Application\DTO\StatisticsFilterScope;
use App\Statistics\Application\StatisticsPeriodResolver;
use App\Statistics\Infrastructure\Query\Overview\GetOverviewDashboardMetricsQuery;
use App\Statistics\Infrastructure\Query\Overview\OverviewQueryCriteria;
use App\User\Domain\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * Fixture, with the clock at 2025-06-01 (last 12 months: 2024-07-01 up to 2025-06-01):
 *
 * | Row | Hospital | Created              | Gender | Urgency    | Age | Transport | Flags                        |
 * |-----|----------|----------------------|--------|------------|-----|-----------|------------------------------|
 * | A1  | A        | Tue 2025-04-01 08:00 | F      | inpatient  | 40  | 30 min    | physician, ventilated, resus |
 * | A2  | A        | Sat 2025-03-15 10:00 | M      | emergency  | 60  | 10 min    | CPR, cath lab                |
 * | A3  | A        | Tue 2025-02-04 14:00 | X      | outpatient | 70  | 20 min    | infection                    |
 * | A4  | A        | Sat 2024-06-15 10:00 | M      | emergency  | 50  | 15 min    | before the last 12 months    |
 * | B1  | B        | Tue 2025-04-01 09:00 | M      | emergency  | 30  | 5 min     | other hospital               |
 */
#[ResetDatabase]
final class GetOverviewDashboardMetricsQueryTest extends KernelTestCase
{
    use ClockSensitiveTrait;

    public function testCountsOnlyTheScopedHospitalInsideThePeriod(): void
    {
        [$hospitalA] = $this->createFixture();
        $bounds = StatisticsPeriodResolver::resolve(
            new StatisticsFilter(StatisticsFilterScope::Hospital, $hospitalA->getId(), null, StatisticsFilterPeriod::Last12Months),
        );

        $result = $this->query()(OverviewQueryCriteria::fromPeriodBounds($bounds, [$hospitalA->getId()]));

        // A1, A2 and A3; A4 is before the period, B1 belongs to another hospital.
        self::assertSame(3, $result->scopedTotal);
        self::assertSame(
            ['with_physician' => 1, 'cpr' => 1, 'ventilated' => 1, 'shock' => 3, 'pregnant' => 1, 'work_accident' => 2, 'infectious' => 1, 'cathlab' => 1, 'resus' => 1],
            [
                'with_physician' => $result->withPhysician,
                'cpr' => $result->cpr,
                'ventilated' => $result->ventilated,
                'shock' => $result->shock,
                'pregnant' => $result->pregnant,
                'work_accident' => $result->workAccident,
                'infectious' => $result->infectious,
                'cathlab' => $result->cathlab,
                'resus' => $result->resus,
            ],
        );
        self::assertSame(['M' => 1, 'F' => 1, 'X' => 1], $result->genderCounts);
        self::assertSame([1 => 1, 2 => 1, 3 => 1], $result->urgencyCounts);
        self::assertSame(0, $result->nightDaytime);
        self::assertSame(1, $result->weekend);
        self::assertSame(
            ['40_49' => 1, '60_69' => 1, '70_79' => 1],
            array_filter($result->ageGroupCounts, static fn (int $count): bool => $count > 0),
        );
        // Mean of 30, 10 and 20 minutes.
        self::assertSame(20.0, $result->meanTransportMinutes);
        self::assertSame([$hospitalA->getId()], $result->hospitalsByCell['scoped_total']);
    }

    public function testCountsEveryHospitalWithoutHospitalScope(): void
    {
        [$hospitalA, $hospitalB] = $this->createFixture();
        $bounds = StatisticsPeriodResolver::resolve(
            new StatisticsFilter(StatisticsFilterScope::Public, null, null, StatisticsFilterPeriod::Last12Months),
        );

        $result = $this->query()(OverviewQueryCriteria::fromPeriodBounds($bounds, null));

        // A1, A2, A3 and B1.
        self::assertSame(4, $result->scopedTotal);
        self::assertSame(['M' => 2, 'F' => 1, 'X' => 1], $result->genderCounts);
        self::assertSame([1 => 2, 2 => 1, 3 => 1], $result->urgencyCounts);
        self::assertEqualsCanonicalizing([$hospitalA->getId(), $hospitalB->getId()], $result->hospitalsByCell['scoped_total']);
    }

    public function testAllTimeIncludesRowsBeforeTheLast12Months(): void
    {
        [$hospitalA] = $this->createFixture();
        $bounds = StatisticsPeriodResolver::resolve(
            new StatisticsFilter(StatisticsFilterScope::Hospital, $hospitalA->getId(), null, StatisticsFilterPeriod::AllTime),
        );

        $result = $this->query()(OverviewQueryCriteria::fromPeriodBounds($bounds, [$hospitalA->getId()]));

        // A1 to A4; A2 and A4 are on a Saturday.
        self::assertNull($bounds->from);
        self::assertSame(4, $result->scopedTotal);
        self::assertSame(['M' => 2, 'F' => 1, 'X' => 1], $result->genderCounts);
        self::assertSame(2, $result->weekend);
    }

    public function testEmptyHospitalScopeCountsNothing(): void
    {
        $this->createFixture();
        $bounds = StatisticsPeriodResolver::resolve(
            new StatisticsFilter(StatisticsFilterScope::Public, null, null, StatisticsFilterPeriod::Last12Months),
        );

        $result = $this->query()(OverviewQueryCriteria::fromPeriodBounds($bounds, []));

        self::assertSame(0, $result->scopedTotal);
        self::assertSame([], $result->hospitalsByCell);
    }

    private function query(): GetOverviewDashboardMetricsQuery
    {
        return self::getContainer()->get(GetOverviewDashboardMetricsQuery::class);
    }

    /**
     * @return array{Hospital, Hospital}
     */
    private function createFixture(): array
    {
        self::mockTime('2025-06-01 12:00:00');
        self::bootKernel();

        $state = StateFactory::createOne(['name' => 'DashboardMetricsState']);
        $dispatchArea = DispatchAreaFactory::createOne(['name' => 'DashboardMetricsDispatch', 'state' => $state]);
        $hospitalA = HospitalFactory::createOne([
            'name' => 'DashboardMetricsHospitalA',
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'tier' => HospitalTier::FULL,
            'location' => HospitalLocation::URBAN,
        ]);
        $hospitalB = HospitalFactory::createOne([
            'name' => 'DashboardMetricsHospitalB',
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'tier' => HospitalTier::BASIC,
            'location' => HospitalLocation::RURAL,
        ]);
        SpecialityFactory::createOne(['name' => 'DashboardMetricsSpec']);
        DepartmentFactory::createOne(['name' => 'DashboardMetricsDept']);
        AssignmentFactory::createOne(['name' => 'DashboardMetricsAssign']);
        OccasionFactory::createOne(['name' => 'DashboardMetricsOcc']);
        SecondaryTransportFactory::createOne(['name' => 'DashboardMetricsSec']);
        IndicationRawFactory::createOne(['name' => 'DashboardMetricsRaw', 'code' => 912_350]);
        $infection = InfectionFactory::createOne(['name' => 'DashboardMetricsInf']);

        $this->allocation($hospitalA, '2025-04-01 08:00:00', 30, AllocationGender::FEMALE, AllocationUrgency::INPATIENT, 40, ['isWithPhysician' => true, 'isVentilated' => true, 'requiresResus' => true, 'isShock' => true, 'isPregnant' => true]);
        $this->allocation($hospitalA, '2025-03-15 10:00:00', 10, AllocationGender::MALE, AllocationUrgency::EMERGENCY, 60, ['isCPR' => true, 'requiresCathlab' => true, 'isShock' => true, 'isWorkAccident' => true]);
        $this->allocation($hospitalA, '2025-02-04 14:00:00', 20, AllocationGender::OTHER, AllocationUrgency::OUTPATIENT, 70, ['infection' => $infection, 'isShock' => true, 'isWorkAccident' => true]);
        $this->allocation($hospitalA, '2024-06-15 10:00:00', 15, AllocationGender::MALE, AllocationUrgency::EMERGENCY, 50);
        $this->allocation($hospitalB, '2025-04-01 09:00:00', 5, AllocationGender::MALE, AllocationUrgency::EMERGENCY, 30);

        return [$hospitalA, $hospitalB];
    }

    /**
     * @param array<string, bool|Infection> $flags
     */
    private function allocation(
        Hospital $hospital,
        string $createdAt,
        int $transportMinutes,
        AllocationGender $gender,
        AllocationUrgency $urgency,
        int $age,
        array $flags = [],
    ): void {
        $import = ImportFactory::createOne(['hospital' => $hospital, 'createdBy' => UserFactory::createOne()]);
        $created = new \DateTimeImmutable($createdAt);

        AllocationFactory::createOne([
            'import' => $import,
            'hospital' => $hospital,
            'state' => $hospital->getState(),
            'dispatchArea' => $hospital->getDispatchArea(),
            'gender' => $gender,
            'urgency' => $urgency,
            'transportType' => AllocationTransportType::GROUND,
            'age' => $age,
            'requiresResus' => false,
            'requiresCathlab' => false,
            'isCPR' => false,
            'isVentilated' => false,
            'isShock' => false,
            'isPregnant' => false,
            'isWorkAccident' => false,
            'isWithPhysician' => false,
            'occasion' => null,
            'infection' => null,
            'indicationNormalized' => IndicationNormalizedFactory::createOne(),
            'createdAt' => $created,
            'arrivalAt' => $created->modify(sprintf('+%d minutes', $transportMinutes)),
            ...$flags,
        ]);

        self::getContainer()->get(AllocationStatsProjectionRebuildInterface::class)->rebuildForImport($import->getId());
    }
}
