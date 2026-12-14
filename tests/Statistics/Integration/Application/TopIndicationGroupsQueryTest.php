<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\Application;

use App\Allocation\Domain\Entity\IndicationGroup;
use App\Allocation\Domain\Enum\AllocationUrgency;
use App\Allocation\Infrastructure\Factory\AllocationFactory;
use App\Allocation\Infrastructure\Factory\AssignmentFactory;
use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\IndicationGroupFactory;
use App\Allocation\Infrastructure\Factory\IndicationNormalizedFactory;
use App\Allocation\Infrastructure\Factory\IndicationRawFactory;
use App\Allocation\Infrastructure\Factory\SpecialityFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Statistics\Application\Contract\AllocationStatsProjectionRebuildInterface;
use App\Statistics\Application\DTO\StatisticsContext;
use App\Statistics\Application\DTO\StatisticsDrawerFilter;
use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\Application\DTO\StatisticsFilterPeriod;
use App\Statistics\Application\DTO\StatisticsFilterScope;
use App\Statistics\Application\Mapping\AllocationStatsUrgencyProjectionCode;
use App\Statistics\Application\TopIndicationGroupsQuery;
use App\User\Domain\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

#[ResetDatabase]
final class TopIndicationGroupsQueryTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use Factories;

    public function testFetchReturnsGroupsOrderedByAllocationCount(): void
    {
        self::mockTime('2026-05-15 10:00:00');
        self::bootKernel();

        $user = UserFactory::createOne(['username' => 'top-groups-query-'.bin2hex(random_bytes(4))]);
        $state = StateFactory::createOne(['name' => 'TopGroupsQueryState']);
        $dispatchArea = DispatchAreaFactory::createOne(['name' => 'TopGroupsQueryDispatch', 'state' => $state]);
        $hospital = HospitalFactory::createOne([
            'name' => 'TopGroupsQueryHospital',
            'state' => $state,
            'dispatchArea' => $dispatchArea,
        ]);

        SpecialityFactory::createOne(['name' => 'TopGroupsQuerySpec']);
        DepartmentFactory::createOne(['name' => 'TopGroupsQueryDept']);
        AssignmentFactory::createOne(['name' => 'TopGroupsQueryAssign']);
        IndicationRawFactory::createOne(['name' => 'TopGroupsQueryRaw', 'code' => 912_365]);

        $indicationA = IndicationNormalizedFactory::createOne(['name' => 'Top Groups Indication A']);
        $indicationB = IndicationNormalizedFactory::createOne(['name' => 'Top Groups Indication B']);
        $groupA = IndicationGroupFactory::createOne(['name' => 'Leading Group', 'createdBy' => $user]);
        $groupB = IndicationGroupFactory::createOne(['name' => 'Smaller Group', 'createdBy' => $user]);

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $groupAEntity = $entityManager->find(IndicationGroup::class, $groupA->getId());
        $groupBEntity = $entityManager->find(IndicationGroup::class, $groupB->getId());
        self::assertNotNull($groupAEntity);
        self::assertNotNull($groupBEntity);
        $groupAEntity->addIndication($indicationA);
        $groupBEntity->addIndication($indicationB);
        $entityManager->flush();

        $import = ImportFactory::createOne(['name' => 'TopGroupsQueryImport', 'hospital' => $hospital, 'createdBy' => $user]);

        AllocationFactory::createMany(2, [
            'import' => $import,
            'hospital' => $hospital,
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'indicationNormalized' => $indicationA,
            'createdAt' => new \DateTimeImmutable('2026-04-01 12:00:00'),
            'arrivalAt' => new \DateTimeImmutable('2026-04-01 12:20:00'),
        ]);

        AllocationFactory::createOne([
            'import' => $import,
            'hospital' => $hospital,
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'indicationNormalized' => $indicationB,
            'createdAt' => new \DateTimeImmutable('2026-04-02 12:00:00'),
            'arrivalAt' => new \DateTimeImmutable('2026-04-02 12:20:00'),
        ]);

        self::getContainer()->get(AllocationStatsProjectionRebuildInterface::class)->rebuildForImport($import->getId());

        $result = self::getContainer()->get(TopIndicationGroupsQuery::class)->fetch(
            new StatisticsContext(
                $user,
                new StatisticsFilter(StatisticsFilterScope::Hospital, $hospital->getId(), null, StatisticsFilterPeriod::Last12Months),
            ),
            10,
        );

        self::assertSame(3, $result['totalAllocations']);
        self::assertCount(2, $result['rows']);
        self::assertSame('Leading Group', $result['rows'][0]['label']);
        self::assertSame(2, $result['rows'][0]['count']);
        self::assertSame((int) $groupA->getId(), $result['rows'][0]['groupId']);
        self::assertSame('Smaller Group', $result['rows'][1]['label']);
        self::assertSame(1, $result['rows'][1]['count']);
    }

    /**
     * #1041: group A holds 2 emergency and 1 inpatient case, group B 2 inpatient cases. With "emergency" only group A
     * remains, with 2 of 2 cases.
     */
    public function testTheDrawerFilterNarrowsGroupsAndTotal(): void
    {
        self::mockTime('2026-11-30 12:00:00');
        self::bootKernel();

        $user = UserFactory::createOne(['username' => 'top-groups-drawer-'.bin2hex(random_bytes(4))]);
        $state = StateFactory::createOne(['name' => 'TopGroupsDrawerState']);
        $dispatchArea = DispatchAreaFactory::createOne(['name' => 'TopGroupsDrawerDispatch', 'state' => $state]);
        $hospital = HospitalFactory::createOne(['name' => 'TopGroupsDrawerHospital', 'state' => $state, 'dispatchArea' => $dispatchArea]);
        SpecialityFactory::createOne(['name' => 'TopGroupsDrawerSpec']);
        DepartmentFactory::createOne(['name' => 'TopGroupsDrawerDept']);
        AssignmentFactory::createOne(['name' => 'TopGroupsDrawerAssign']);
        IndicationRawFactory::createOne(['name' => 'TopGroupsDrawerRaw', 'code' => 912_433]);
        $indicationA = IndicationNormalizedFactory::createOne(['name' => 'Top Groups Drawer A']);
        $indicationB = IndicationNormalizedFactory::createOne(['name' => 'Top Groups Drawer B']);
        $groupA = IndicationGroupFactory::createOne(['name' => 'Drawer Group A', 'createdBy' => $user]);
        $groupB = IndicationGroupFactory::createOne(['name' => 'Drawer Group B', 'createdBy' => $user]);
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->find(IndicationGroup::class, $groupA->getId())?->addIndication($indicationA);
        $entityManager->find(IndicationGroup::class, $groupB->getId())?->addIndication($indicationB);
        $entityManager->flush();
        $import = ImportFactory::createOne(['name' => 'TopGroupsDrawerImport', 'hospital' => $hospital, 'createdBy' => $user]);
        $defaults = [
            'import' => $import,
            'hospital' => $hospital,
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'createdAt' => new \DateTimeImmutable('2026-04-01 12:00:00'),
            'arrivalAt' => new \DateTimeImmutable('2026-04-01 12:20:00'),
        ];
        AllocationFactory::createMany(2, [...$defaults, 'indicationNormalized' => $indicationA, 'urgency' => AllocationUrgency::EMERGENCY]);
        AllocationFactory::createOne([...$defaults, 'indicationNormalized' => $indicationA, 'urgency' => AllocationUrgency::INPATIENT]);
        AllocationFactory::createMany(2, [...$defaults, 'indicationNormalized' => $indicationB, 'urgency' => AllocationUrgency::INPATIENT]);
        self::getContainer()->get(AllocationStatsProjectionRebuildInterface::class)->rebuildForImport($import->getId());

        $filter = new StatisticsFilter(StatisticsFilterScope::Hospital, $hospital->getId(), null, StatisticsFilterPeriod::Last12Months);
        $query = self::getContainer()->get(TopIndicationGroupsQuery::class);
        $counts = static function (array $result): array {
            $counts = ['total' => $result['totalAllocations']];
            foreach ($result['rows'] as $row) {
                $counts[$row['label']] = $row['count'];
            }

            return $counts;
        };

        self::assertSame(
            ['total' => 5, 'Drawer Group A' => 3, 'Drawer Group B' => 2],
            $counts($query->fetch(new StatisticsContext($user, $filter), 10)),
        );
        self::assertSame(
            ['total' => 2, 'Drawer Group A' => 2],
            $counts($query->fetch(new StatisticsContext($user, $filter, null, new StatisticsDrawerFilter(urgency: AllocationStatsUrgencyProjectionCode::Emergency->value)), 10)),
        );
    }
}
