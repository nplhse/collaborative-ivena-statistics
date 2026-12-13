<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\CaseFlow;

use App\Allocation\Domain\Entity\DispatchArea;
use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Domain\Entity\State;
use App\Allocation\Infrastructure\Factory\AllocationFactory;
use App\Allocation\Infrastructure\Factory\AssignmentFactory;
use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\IndicationRawFactory;
use App\Allocation\Infrastructure\Factory\SpecialityFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Statistics\Application\Contract\AllocationStatsProjectionRebuildInterface;
use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\Application\DTO\StatisticsFilterPeriod;
use App\Statistics\Application\DTO\StatisticsFilterScope;
use App\Statistics\Application\DTO\StatisticsPeriodBounds;
use App\Statistics\Application\DTO\StatisticsScopeCriteria;
use App\Statistics\CaseFlow\Application\CaseFlowComparisonCheck;
use App\Statistics\CaseFlow\Application\DTO\CaseFlowCriteria;
use App\Statistics\CaseFlow\Application\DTO\CaseFlowMode;
use App\Statistics\CaseFlow\Infrastructure\Query\CaseFlowCasesPerHospitalQuery;
use App\Statistics\CaseFlow\Infrastructure\Query\CaseFlowDispatchAreaMatch;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * #2516: the dispatch-area scope of Case Flow is checked on the hospitals its populations contain.
 *
 * Fixture: dispatch area A with the hospitals A1 and A2, dispatch area B with B1, B2 and B3. Area A sends 10 cases
 * to each of the five hospitals, so five hospitals received cases from A (the scope choice counts these), but only
 * A1 and A2 are located in A.
 */
#[ResetDatabase]
final class CaseFlowComparisonCheckTest extends KernelTestCase
{
    use Factories;

    private State $state;

    private DispatchArea $areaA;

    private User $creator;

    /** @var array<string, Hospital> */
    private array $hospitals = [];

    public function testCatchmentWithTwoHospitalsIsWithheldAlthoughFiveHospitalsReceivedCases(): void
    {
        $this->seed();

        $query = self::getContainer()->get(CaseFlowCasesPerHospitalQuery::class);
        $scope = new StatisticsScopeCriteria(null, dispatchAreaId: $this->areaA->getId());
        self::assertSame(
            [$this->id('A1') => 10, $this->id('A2') => 10],
            $this->sorted($query->fetch(null, null, $scope, null, null, CaseFlowDispatchAreaMatch::Catchment)),
        );
        self::assertCount(5, $query->fetch(null, null, $scope, null, null, CaseFlowDispatchAreaMatch::Related));

        self::assertTrue($this->check()->isWithheld(UserFactory::createOne(['roles' => ['ROLE_USER']]), $this->criteria()));
        self::assertTrue($this->check()->isWithheld(null, $this->criteria()));
    }

    public function testCatchmentWithThreeHospitalsIsShown(): void
    {
        $this->seed();
        $this->hospitalWithCases('A3', $this->areaA, 10);

        self::assertFalse($this->check()->isWithheld(UserFactory::createOne(['roles' => ['ROLE_USER']]), $this->criteria()));
    }

    public function testCatchmentOfOwnHospitalsOnlyIsShown(): void
    {
        $owner = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $this->seed($owner);

        // Catchment: A1 and A2 are both own. Related: B1, B2 and B3 are foreign, 10 cases each.
        self::assertFalse($this->check()->isWithheld($owner, $this->criteria()));
    }

    public function testAdministratorsAreExempt(): void
    {
        $this->seed();

        self::assertFalse($this->check()->isWithheld(UserFactory::new()->asAdmin()->create(), $this->criteria()));
    }

    public function testOtherScopesAreNotCheckedHere(): void
    {
        $this->seed();

        $criteria = new CaseFlowCriteria(
            new StatisticsFilter(StatisticsFilterScope::Public, null, null, StatisticsFilterPeriod::AllTime),
            new StatisticsScopeCriteria(null),
            new StatisticsPeriodBounds(null),
            CaseFlowMode::SystemFlow,
        );

        self::assertFalse($this->check()->isWithheld(null, $criteria));
    }

    private function seed(?User $ownerOfAreaAHospitals = null): void
    {
        self::bootKernel();

        $this->creator = UserFactory::createOne(['username' => 'cf-check-'.bin2hex(random_bytes(4))]);
        $this->state = StateFactory::createOne(['name' => 'CfCheckState']);
        $this->areaA = DispatchAreaFactory::createOne(['name' => 'CfCheckA', 'state' => $this->state]);
        $areaB = DispatchAreaFactory::createOne(['name' => 'CfCheckB', 'state' => $this->state]);
        SpecialityFactory::createOne(['name' => 'CfCheckSpec']);
        DepartmentFactory::createOne(['name' => 'CfCheckDept']);
        AssignmentFactory::createOne(['name' => 'CfCheckAssign']);
        IndicationRawFactory::createOne(['name' => 'CfCheckRaw', 'code' => 925_160]);

        $this->hospitalWithCases('A1', $this->areaA, 10, $ownerOfAreaAHospitals);
        $this->hospitalWithCases('A2', $this->areaA, 10, $ownerOfAreaAHospitals);
        $this->hospitalWithCases('B1', $areaB, 10);
        $this->hospitalWithCases('B2', $areaB, 10);
        $this->hospitalWithCases('B3', $areaB, 10);
    }

    /**
     * A hospital located in $location that receives $cases cases originating in area A.
     */
    private function hospitalWithCases(string $name, DispatchArea $location, int $cases, ?User $owner = null): void
    {
        $hospital = HospitalFactory::createOne([
            'name' => 'CfCheck'.$name,
            'state' => $this->state,
            'dispatchArea' => $location,
            'isParticipating' => true,
            // Never the viewer by chance: the factory would pick a random existing user.
            'owner' => $owner ?? $this->creator,
        ]);
        $import = ImportFactory::createOne(['name' => 'CfCheckImport'.$name, 'hospital' => $hospital, 'createdBy' => $this->creator]);
        AllocationFactory::createMany($cases, [
            'import' => $import,
            'hospital' => $hospital,
            'state' => $this->state,
            'dispatchArea' => $this->areaA,
            'createdAt' => new \DateTimeImmutable('2026-04-01 09:00:00'),
            'arrivalAt' => new \DateTimeImmutable('2026-04-01 09:20:00'),
        ]);
        self::getContainer()->get(AllocationStatsProjectionRebuildInterface::class)->rebuildForImport($import->getId());

        $this->hospitals[$name] = $hospital;
    }

    private function criteria(): CaseFlowCriteria
    {
        $areaId = (int) $this->areaA->getId();

        return new CaseFlowCriteria(
            new StatisticsFilter(StatisticsFilterScope::DispatchArea, null, null, StatisticsFilterPeriod::AllTime, dispatchAreaId: $areaId),
            new StatisticsScopeCriteria(null, dispatchAreaId: $areaId),
            new StatisticsPeriodBounds(null),
            CaseFlowMode::SystemFlow,
        );
    }

    private function id(string $name): int
    {
        return (int) $this->hospitals[$name]->getId();
    }

    /**
     * @param array<int, int> $cases
     *
     * @return array<int, int>
     */
    private function sorted(array $cases): array
    {
        ksort($cases);

        return $cases;
    }

    private function check(): CaseFlowComparisonCheck
    {
        return self::getContainer()->get(CaseFlowComparisonCheck::class);
    }
}
