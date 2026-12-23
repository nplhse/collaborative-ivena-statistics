<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\CaseFlow;

use App\Allocation\Domain\Entity\DispatchArea;
use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Domain\Entity\State;
use App\Allocation\Domain\Enum\AllocationGender;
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
use App\Statistics\Application\Cohort\HospitalCohortResolver;
use App\Statistics\Application\Contract\AllocationStatsProjectionRebuildInterface;
use App\Statistics\Application\DTO\StatisticsDrawerFilter;
use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\Application\DTO\StatisticsFilterPeriod;
use App\Statistics\Application\DTO\StatisticsFilterScope;
use App\Statistics\Application\DTO\StatisticsPeriodBounds;
use App\Statistics\Application\DTO\StatisticsScopeCriteria;
use App\Statistics\Application\Mapping\AllocationStatsGenderProjectionCode;
use App\Statistics\CaseFlow\Application\CaseFlowComparisonCheck;
use App\Statistics\CaseFlow\Application\CaseFlowDashboardService;
use App\Statistics\CaseFlow\Application\DTO\CaseFlowCriteria;
use App\Statistics\CaseFlow\Application\DTO\CaseFlowInsight;
use App\Statistics\CaseFlow\Application\DTO\CaseFlowMode;
use App\Statistics\CaseFlow\Infrastructure\Query\CaseFlowCasesPerHospitalQuery;
use App\Statistics\CaseFlow\Infrastructure\Query\CaseFlowDispatchAreaMatch;
use App\Tests\Support\Foundry\CreatesDataForTheClass;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use DAMA\DoctrineTestBundle\PHPUnit\ShareSetUpBeforeClassChanges;
use Doctrine\ORM\EntityManagerInterface;

/**
 * #2516, #2529: every Case Flow scope is checked on the hospitals its populations contain after period and drawer
 * filter. #2541: so is the public baseline behind two insights, without the drawer filter.
 *
 * Fixture: state S with dispatch area A (hospitals A1 and A2) and dispatch area B (B1, B2 and B3). Area A sends 10
 * male cases in April 2026 to each of the five hospitals, so five hospitals received cases from A (the scope choice
 * counts these), but only A1 and A2 are located in A. A1, A2 and B1 are urban basic hospitals, B2 is rural basic and
 * B3 urban full. A1 and A2 belong to one participant, the other hospitals to another user. Tests add further cases
 * where they need them. The fixture is created once for the class (#2817).
 */
#[ShareSetUpBeforeClassChanges]
final class CaseFlowComparisonCheckTest extends DatabaseKernelTestCase
{
    use CreatesDataForTheClass;

    private static int $stateId = 0;

    private static int $areaAId = 0;

    private static int $creatorId = 0;

    private static int $ownerId = 0;

    /** @var array<string, int> */
    private static array $hospitalIds = [];

    #[\Override]
    public static function setUpBeforeClass(): void
    {
        self::createDataForTheClass(static function (): void {
            self::seed();
        });
    }

    public function testCatchmentWithTwoHospitalsIsWithheldAlthoughFiveHospitalsReceivedCases(): void
    {
        $query = self::getContainer()->get(CaseFlowCasesPerHospitalQuery::class);
        $scope = new StatisticsScopeCriteria(null, dispatchAreaId: self::$areaAId);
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
        self::hospitalWithCases('A3', $this->areaA(), 10, $this->creator());

        self::assertFalse($this->check()->isWithheld(UserFactory::createOne(['roles' => ['ROLE_USER']]), $this->criteria()));
    }

    public function testCatchmentOfOwnHospitalsOnlyIsShown(): void
    {
        $owner = $this->owner();

        // Catchment: A1 and A2 are both own. Related: B1, B2 and B3 are foreign, 10 cases each.
        self::assertFalse($this->check()->isWithheld($owner, $this->criteria()));
    }

    public function testAdministratorsAreExempt(): void
    {
        self::assertFalse($this->check()->isWithheld(UserFactory::new()->asAdmin()->create(), $this->criteria()));
    }

    public function testPublicScopeWithFiveHospitalsIsShown(): void
    {
        // 5 hospitals with 10 cases each: the largest holds 20 % of the cases.
        self::assertFalse($this->check()->isWithheld(null, $this->publicCriteria()));
    }

    public function testPublicScopeIsWithheldWhenThePeriodLeavesOneHospital(): void
    {
        self::addCases($this->hospital('B1'), 10, createdAt: '2026-06-10 09:00:00');

        // All time: B1 holds 20 of 60 cases. June 2026: only B1's 10 cases.
        self::assertFalse($this->check()->isWithheld(null, $this->publicCriteria()));
        self::assertTrue($this->check()->isWithheld(null, $this->publicCriteria($this->june())));
    }

    public function testPublicScopeIsWithheldWhenTheDrawerFilterLeavesTwoHospitals(): void
    {
        self::addCases($this->hospital('B1'), 10, gender: AllocationGender::FEMALE);
        self::addCases($this->hospital('B2'), 10, gender: AllocationGender::FEMALE);
        $female = new StatisticsDrawerFilter(gender: AllocationStatsGenderProjectionCode::Female->value);
        $male = new StatisticsDrawerFilter(gender: AllocationStatsGenderProjectionCode::Male->value);

        // Female: B1 and B2 with 10 cases each. Male: the five hospitals of the fixture.
        self::assertTrue($this->check()->isWithheld(null, $this->publicCriteria(drawerFilter: $female)));
        self::assertFalse($this->check()->isWithheld(null, $this->publicCriteria(drawerFilter: $male)));
    }

    /**
     * On this page `state` selects the origin state: S sends cases to five hospitals, T only to B1 and B2.
     */
    public function testStateScopeIsCheckedOnTheCasesOriginatingInTheState(): void
    {
        $stateT = StateFactory::createOne(['name' => 'CfCheckStateT']);
        $areaT = DispatchAreaFactory::createOne(['name' => 'CfCheckT', 'state' => $stateT]);
        self::addCases($this->hospital('B1'), 10, $stateT, $areaT);
        self::addCases($this->hospital('B2'), 10, $stateT, $areaT);

        self::assertFalse($this->check()->isWithheld(null, $this->stateCriteria($this->state())));
        self::assertTrue($this->check()->isWithheld(null, $this->stateCriteria($stateT)));
    }

    public function testCohortScopeIsCheckedOnItsHospitals(): void
    {
        // Urban basic: A1, A2 and B1 with 10 cases each. Rural basic: B2 alone.
        self::assertFalse($this->check()->isWithheld(null, $this->cohortCriteria('urban_basic', ['A1', 'A2', 'B1'])));
        self::assertTrue($this->check()->isWithheld(null, $this->cohortCriteria('rural_basic', ['B2'])));
    }

    /**
     * A1 and A2 are the viewer's own hospitals: a scope of own hospitals only needs no minimum, a single foreign
     * hospital is withheld.
     */
    public function testSingleHospitalScopeIsShownForAnOwnHospitalAndWithheldForAForeignOne(): void
    {
        $owner = $this->owner();

        self::assertFalse($this->check()->isWithheld($owner, $this->hospitalScopeCriteria(StatisticsFilterScope::Hospital, ['A1'])));
        self::assertTrue($this->check()->isWithheld($owner, $this->hospitalScopeCriteria(StatisticsFilterScope::Hospital, ['B1'])));
    }

    /**
     * My hospitals only ever contains own hospitals, so it always passes; there is no withheld case for this scope.
     */
    public function testMyHospitalsScopeIsShown(): void
    {
        $owner = $this->owner();

        self::assertFalse($this->check()->isWithheld($owner, $this->hospitalScopeCriteria(StatisticsFilterScope::MyHospitals, ['A1', 'A2'])));
    }

    public function testPublicBaselineIsCheckedInThePeriodForNonAdministrators(): void
    {
        self::addCases($this->hospital('A1'), 10, createdAt: '2026-06-10 09:00:00');
        self::addCases($this->hospital('B1'), 10, createdAt: '2026-06-10 09:00:00');

        // All time: five hospitals. June 2026: A1 and B1 only, also withheld for the owner of A1.
        self::assertFalse($this->check()->isPublicBaselineWithheld(new StatisticsPeriodBounds(null), []));
        self::assertTrue($this->check()->isPublicBaselineWithheld($this->june(), []));
        self::assertTrue($this->check()->isPublicBaselineWithheld($this->june(), [$this->id('A1')]));
        self::assertFalse($this->check()->isPublicBaselineWithheld($this->june(), null));
    }

    /**
     * The page of the own hospital A1 always passes; the insight about its transport time names the public mean.
     * June 2026: A1 has 30 cases with 40 minutes, B1 30 cases with 20 minutes, so the public mean is 30 minutes. B2
     * and B3 then add 30 cases with 20 minutes each: (40 + 20 + 20 + 20) / 4 = 25 minutes.
     */
    public function testTransportInsightIsLeftOutUntilThePublicBaselinePasses(): void
    {
        self::addCases($this->hospital('A1'), 30, createdAt: '2026-06-10 09:00:00', transportMinutes: 40);
        self::addCases($this->hospital('B1'), 30, createdAt: '2026-06-10 09:00:00');

        self::assertNull($this->publicMeanInTransportInsight([$this->id('A1')]));
        self::assertSame(30.0, $this->publicMeanInTransportInsight(null));

        self::addCases($this->hospital('B2'), 30, createdAt: '2026-06-10 09:00:00');
        self::addCases($this->hospital('B3'), 30, createdAt: '2026-06-10 09:00:00');

        self::assertSame(25.0, $this->publicMeanInTransportInsight([$this->id('A1')]));
    }

    /**
     * #2869: June 2026, 10 cases at each of the five hospitals, but only B1 and B2 have a valid transport time (20
     * minutes); the other cases arrive before they were created. The page passes, the mean rests on 20 values from 2
     * hospitals: hidden for a restricted viewer, shown with its 20 values to administrators.
     */
    public function testMeanTransportIsHiddenWhenItsValuesComeFromTwoHospitals(): void
    {
        foreach (['A1', 'A2', 'B3'] as $name) {
            self::addCases($this->hospital($name), 10, createdAt: '2026-06-10 09:00:00', transportMinutes: -5);
        }
        foreach (['B1', 'B2'] as $name) {
            self::addCases($this->hospital($name), 10, createdAt: '2026-06-10 09:00:00');
        }
        $service = self::getContainer()->get(CaseFlowDashboardService::class);
        $criteria = $this->publicCriteria($this->june());

        $restricted = $service->build($criteria, [])->kpis;
        self::assertSame(50, $restricted->totalCases);
        self::assertNull($restricted->meanTransportMinutes);
        self::assertSame('< 3 hospitals with values', $restricted->meanTransportSuppressionLabel);

        $administrator = $service->build($criteria, null)->kpis;
        self::assertSame(20.0, $administrator->meanTransportMinutes);
        self::assertSame(20, $administrator->meanTransportObservations);
        self::assertNull($administrator->meanTransportSuppressionLabel);
    }

    /**
     * The public mean shown on the page of A1 for June 2026, null without the insight.
     *
     * @param list<int>|null $ownHospitalIds
     */
    private function publicMeanInTransportInsight(?array $ownHospitalIds): mixed
    {
        $criteria = new CaseFlowCriteria(
            new StatisticsFilter(StatisticsFilterScope::Hospital, $this->id('A1'), null, StatisticsFilterPeriod::AllTime),
            new StatisticsScopeCriteria([$this->id('A1')]),
            $this->june(),
            CaseFlowMode::HospitalOrigin,
        );
        $insights = self::getContainer()->get(CaseFlowDashboardService::class)->build($criteria, $ownHospitalIds)->insights;
        $insight = array_find($insights, static fn (CaseFlowInsight $insight): bool => 'elevated_transport_time' === $insight->id);

        return $insight?->translationParams['baselineMean'];
    }

    private function june(): StatisticsPeriodBounds
    {
        return new StatisticsPeriodBounds(new \DateTimeImmutable('2026-06-01'), new \DateTimeImmutable('2026-07-01'));
    }

    private static function seed(): void
    {
        $creator = UserFactory::createOne(['username' => 'cf-check-'.bin2hex(random_bytes(4))]);
        $owner = UserFactory::createOne(['username' => 'cf-check-owner-'.bin2hex(random_bytes(4)), 'roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $state = StateFactory::createOne(['name' => 'CfCheckState']);
        $areaA = DispatchAreaFactory::createOne(['name' => 'CfCheckA', 'state' => $state]);
        $areaB = DispatchAreaFactory::createOne(['name' => 'CfCheckB', 'state' => $state]);
        SpecialityFactory::createOne(['name' => 'CfCheckSpec']);
        DepartmentFactory::createOne(['name' => 'CfCheckDept']);
        AssignmentFactory::createOne(['name' => 'CfCheckAssign']);
        IndicationRawFactory::createOne(['name' => 'CfCheckRaw', 'code' => 925_160]);
        self::$stateId = (int) $state->getId();
        self::$areaAId = (int) $areaA->getId();
        self::$creatorId = (int) $creator->getId();
        self::$ownerId = (int) $owner->getId();

        self::hospitalWithCases('A1', $areaA, 10, $owner);
        self::hospitalWithCases('A2', $areaA, 10, $owner);
        self::hospitalWithCases('B1', $areaB, 10, $creator);
        self::hospitalWithCases('B2', $areaB, 10, $creator, HospitalLocation::RURAL);
        self::hospitalWithCases('B3', $areaB, 10, $creator, tier: HospitalTier::FULL);
    }

    /**
     * A hospital located in $location of state S that receives $cases cases originating in area A.
     */
    private static function hospitalWithCases(
        string $name,
        DispatchArea $location,
        int $cases,
        User $owner,
        HospitalLocation $hospitalLocation = HospitalLocation::URBAN,
        HospitalTier $tier = HospitalTier::BASIC,
    ): void {
        $hospital = HospitalFactory::createOne([
            'name' => 'CfCheck'.$name,
            'state' => $location->getState(),
            'dispatchArea' => $location,
            'isParticipating' => true,
            'location' => $hospitalLocation,
            'tier' => $tier,
            // Never the viewer by chance: the factory would pick a random existing user.
            'owner' => $owner,
        ]);
        self::$hospitalIds[$name] = (int) $hospital->getId();
        self::addCases($hospital, $cases);
    }

    /**
     * $cases cases assigned to $hospital, by default male, originating in area A of state S in April 2026 and with a
     * transport time of 20 minutes.
     */
    private static function addCases(
        Hospital $hospital,
        int $cases,
        ?State $originState = null,
        ?DispatchArea $originArea = null,
        string $createdAt = '2026-04-01 09:00:00',
        AllocationGender $gender = AllocationGender::MALE,
        int $transportMinutes = 20,
    ): void {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $creator = $entityManager->find(User::class, self::$creatorId);
        $import = ImportFactory::createOne(['name' => 'CfCheckImport'.bin2hex(random_bytes(4)), 'hospital' => $hospital, 'createdBy' => $creator]);
        $created = new \DateTimeImmutable($createdAt);
        AllocationFactory::createMany($cases, [
            'import' => $import,
            'hospital' => $hospital,
            'state' => $originState ?? $entityManager->find(State::class, self::$stateId),
            'dispatchArea' => $originArea ?? $entityManager->find(DispatchArea::class, self::$areaAId),
            'gender' => $gender,
            'createdAt' => $created,
            'arrivalAt' => $created->modify(sprintf('+%d minutes', $transportMinutes)),
        ]);
        self::getContainer()->get(AllocationStatsProjectionRebuildInterface::class)->rebuildForImport($import->getId());
    }

    private function hospital(string $name): Hospital
    {
        $hospital = self::getContainer()->get(EntityManagerInterface::class)->find(Hospital::class, self::$hospitalIds[$name]);
        self::assertInstanceOf(Hospital::class, $hospital);

        return $hospital;
    }

    private function state(): State
    {
        $state = self::getContainer()->get(EntityManagerInterface::class)->find(State::class, self::$stateId);
        self::assertInstanceOf(State::class, $state);

        return $state;
    }

    private function areaA(): DispatchArea
    {
        $area = self::getContainer()->get(EntityManagerInterface::class)->find(DispatchArea::class, self::$areaAId);
        self::assertInstanceOf(DispatchArea::class, $area);

        return $area;
    }

    private function creator(): User
    {
        $creator = self::getContainer()->get(EntityManagerInterface::class)->find(User::class, self::$creatorId);
        self::assertInstanceOf(User::class, $creator);

        return $creator;
    }

    private function owner(): User
    {
        $owner = self::getContainer()->get(EntityManagerInterface::class)->find(User::class, self::$ownerId);
        self::assertInstanceOf(User::class, $owner);

        return $owner;
    }

    private function publicCriteria(
        StatisticsPeriodBounds $period = new StatisticsPeriodBounds(null),
        ?StatisticsDrawerFilter $drawerFilter = null,
    ): CaseFlowCriteria {
        return new CaseFlowCriteria(
            new StatisticsFilter(StatisticsFilterScope::Public, null, null, StatisticsFilterPeriod::AllTime),
            StatisticsScopeCriteria::public(),
            $period,
            CaseFlowMode::SystemFlow,
            $drawerFilter,
        );
    }

    private function stateCriteria(State $state): CaseFlowCriteria
    {
        return new CaseFlowCriteria(
            new StatisticsFilter(StatisticsFilterScope::State, null, null, StatisticsFilterPeriod::AllTime, stateId: $state->getId()),
            // The hospitals located in the state; Case Flow filters the origin state instead.
            new StatisticsScopeCriteria(array_map($this->id(...), array_keys(self::$hospitalIds))),
            new StatisticsPeriodBounds(null),
            CaseFlowMode::SystemFlow,
        );
    }

    /**
     * @param list<string> $members the hospitals of the cohort in the fixture
     */
    private function cohortCriteria(string $cohortKey, array $members): CaseFlowCriteria
    {
        $key = HospitalCohortKey::tryFrom($cohortKey);
        self::assertInstanceOf(HospitalCohortKey::class, $key);
        $cohort = self::getContainer()->get(HospitalCohortResolver::class)->resolve($key);

        return new CaseFlowCriteria(
            new StatisticsFilter(StatisticsFilterScope::HospitalCohort, null, $key, StatisticsFilterPeriod::AllTime),
            new StatisticsScopeCriteria(array_map($this->id(...), $members), $cohort->locationCodeValues(), $cohort->tierCodeValues(), $key),
            new StatisticsPeriodBounds(null),
            CaseFlowMode::SystemFlow,
        );
    }

    /**
     * @param list<string> $hospitals
     */
    private function hospitalScopeCriteria(StatisticsFilterScope $scope, array $hospitals): CaseFlowCriteria
    {
        $ids = array_map($this->id(...), $hospitals);

        return new CaseFlowCriteria(
            new StatisticsFilter($scope, StatisticsFilterScope::Hospital === $scope ? $ids[0] : null, null, StatisticsFilterPeriod::AllTime),
            new StatisticsScopeCriteria($ids),
            new StatisticsPeriodBounds(null),
            CaseFlowMode::SystemFlow,
        );
    }

    private function criteria(): CaseFlowCriteria
    {
        $areaId = self::$areaAId;

        return new CaseFlowCriteria(
            new StatisticsFilter(StatisticsFilterScope::DispatchArea, null, null, StatisticsFilterPeriod::AllTime, dispatchAreaId: $areaId),
            new StatisticsScopeCriteria(null, dispatchAreaId: $areaId),
            new StatisticsPeriodBounds(null),
            CaseFlowMode::SystemFlow,
        );
    }

    private function id(string $name): int
    {
        return self::$hospitalIds[$name];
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
