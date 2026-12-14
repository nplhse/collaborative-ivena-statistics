<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\Controller;

use App\Allocation\Domain\Enum\AllocationGender;
use App\Allocation\Domain\Enum\AllocationUrgency;
use App\Allocation\Domain\Enum\HospitalLocation;
use App\Allocation\Domain\Enum\HospitalTier;
use App\Allocation\Infrastructure\Factory\AllocationFactory;
use App\Allocation\Infrastructure\Factory\AssignmentFactory;
use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\IndicationRawFactory;
use App\Allocation\Infrastructure\Factory\SpecialityFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Statistics\Application\Cohort\HospitalCohortKey;
use App\Statistics\Application\Contract\AllocationStatsProjectionRebuildInterface;
use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\Application\DTO\StatisticsFilterPeriod;
use App\Statistics\Application\DTO\StatisticsFilterScope;
use App\Statistics\UI\Http\Controller\StatisticsPageQueryKeys;
use App\Statistics\UI\Http\Controller\StatisticsPageViewModelBuilder;
use App\Tests\Support\MaterializedView\RefreshesStatisticsMaterializedViewsTrait;
use App\User\Domain\Factory\UserFactory;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * State, dispatch area and cohort menus need eligible scopes from the materialized views.
 */
#[ResetDatabase]
#[Group('materialized-view')]
final class StatisticsPageViewModelBuilderScopeMenusTest extends KernelTestCase
{
    use Factories;
    use RefreshesStatisticsMaterializedViewsTrait;

    private StatisticsPageViewModelBuilder $builder;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->builder = self::getContainer()->get(StatisticsPageViewModelBuilder::class);
    }

    public function testBuildsStateAndDispatchSecondaryMenusAfterMaterializedViewRefresh(): void
    {
        $user = UserFactory::createOne(['username' => 'comparison-vm-'.bin2hex(random_bytes(4))]);
        $state = StateFactory::createOne(['name' => 'ComparisonVmState']);
        $dispatchArea = DispatchAreaFactory::createOne(['name' => 'ComparisonVmDispatch', 'state' => $state]);
        $hospitalA = HospitalFactory::createOne([
            'name' => 'ComparisonVmHospitalA',
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'tier' => HospitalTier::FULL,
            'location' => HospitalLocation::URBAN,
        ]);
        $hospitalB = HospitalFactory::createOne([
            'name' => 'ComparisonVmHospitalB',
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'tier' => HospitalTier::FULL,
            'location' => HospitalLocation::URBAN,
        ]);
        $hospitalC = HospitalFactory::createOne([
            'name' => 'ComparisonVmHospitalC',
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'tier' => HospitalTier::FULL,
            'location' => HospitalLocation::URBAN,
        ]);

        SpecialityFactory::createOne(['name' => 'ComparisonVmSpec']);
        DepartmentFactory::createOne(['name' => 'ComparisonVmDept']);
        AssignmentFactory::createOne(['name' => 'ComparisonVmAssign']);
        IndicationRawFactory::createOne(['name' => 'ComparisonVmRaw', 'code' => 912_402]);

        $importA = ImportFactory::createOne(['name' => 'ComparisonVmImportA', 'hospital' => $hospitalA, 'createdBy' => $user]);
        $importB = ImportFactory::createOne(['name' => 'ComparisonVmImportB', 'hospital' => $hospitalB, 'createdBy' => $user]);
        $importC = ImportFactory::createOne(['name' => 'ComparisonVmImportC', 'hospital' => $hospitalC, 'createdBy' => $user]);

        AllocationFactory::createOne([
            'import' => $importA,
            'hospital' => $hospitalA,
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'gender' => AllocationGender::MALE,
            'urgency' => AllocationUrgency::EMERGENCY,
            'createdAt' => new \DateTimeImmutable('2025-06-01 10:00:00'),
            'arrivalAt' => new \DateTimeImmutable('2025-06-01 10:20:00'),
        ]);
        AllocationFactory::createOne([
            'import' => $importB,
            'hospital' => $hospitalB,
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'gender' => AllocationGender::FEMALE,
            'urgency' => AllocationUrgency::INPATIENT,
            'createdAt' => new \DateTimeImmutable('2025-06-02 11:00:00'),
            'arrivalAt' => new \DateTimeImmutable('2025-06-02 11:20:00'),
        ]);
        AllocationFactory::createOne([
            'import' => $importC,
            'hospital' => $hospitalC,
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'gender' => AllocationGender::FEMALE,
            'urgency' => AllocationUrgency::INPATIENT,
            'createdAt' => new \DateTimeImmutable('2025-06-02 11:00:00'),
            'arrivalAt' => new \DateTimeImmutable('2025-06-02 11:20:00'),
        ]);

        $rebuilder = self::getContainer()->get(AllocationStatsProjectionRebuildInterface::class);
        $rebuilder->rebuildForImport($importA->getId());
        $rebuilder->rebuildForImport($importB->getId());
        $rebuilder->rebuildForImport($importC->getId());
        $this->refreshStatisticsMaterializedViews();

        $stateModel = $this->builder->build(
            new Request(query: [
                'comparison_scope' => 'state:'.$state->getId(),
            ]),
            'app_stats_benchmarking',
            null,
            new StatisticsFilter(
                StatisticsFilterScope::State,
                null,
                null,
                StatisticsFilterPeriod::Month,
                2025,
                6,
                stateId: $state->getId(),
            ),
            StatisticsPageQueryKeys::comparison(),
            false,
            [],
        );

        self::assertTrue($this->hasMenuKey($stateModel->scopePrimaryMenu, 'state_group'));
        self::assertTrue($stateModel->showScopeSecondaryPicker);
        self::assertSame('ComparisonVmState', $stateModel->headingScope);
        self::assertNotNull($stateModel->scopeSecondaryDropdownLabel);

        $dispatchModel = $this->builder->build(
            new Request(query: [
                'comparison_scope' => 'dispatch_area:'.$dispatchArea->getId(),
            ]),
            'app_stats_benchmarking',
            null,
            new StatisticsFilter(
                StatisticsFilterScope::DispatchArea,
                null,
                null,
                StatisticsFilterPeriod::Quarter,
                2025,
                null,
                2,
                dispatchAreaId: $dispatchArea->getId(),
            ),
            StatisticsPageQueryKeys::comparison(),
            false,
            [],
        );

        self::assertTrue($this->hasMenuKey($dispatchModel->scopePrimaryMenu, 'dispatch_area_group'));
        self::assertSame('ComparisonVmDispatch', $dispatchModel->headingScope);

        $cohortKey = new HospitalCohortKey(HospitalLocation::URBAN, HospitalTier::FULL);
        $cohortModel = $this->builder->build(
            new Request(query: [
                'comparison_scope' => 'hospital_cohort:'.$cohortKey->value(),
            ]),
            'app_stats_benchmarking',
            null,
            new StatisticsFilter(
                StatisticsFilterScope::HospitalCohort,
                null,
                $cohortKey,
                StatisticsFilterPeriod::Year,
                2025,
            ),
            StatisticsPageQueryKeys::comparison(),
            false,
            [],
        );

        self::assertTrue($this->hasMenuKey($cohortModel->scopePrimaryMenu, 'cohort_group'));
        self::assertTrue($cohortModel->showScopeSecondaryPicker);
        self::assertNotEmpty($cohortModel->scopeSecondaryMenu);
    }

    /**
     * @param list<array{key: string, label: string, url: string, active: bool}> $menu
     */
    private function hasMenuKey(array $menu, string $key): bool
    {
        return array_any($menu, fn (array $item): bool => $item['key'] === $key);
    }
}
