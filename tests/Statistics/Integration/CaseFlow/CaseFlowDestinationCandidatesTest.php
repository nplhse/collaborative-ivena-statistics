<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\CaseFlow;

use App\Allocation\Domain\Entity\DispatchArea;
use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Domain\Entity\State;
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
use App\Statistics\Application\Contract\AllocationStatsProjectionRebuildInterface;
use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\Application\DTO\StatisticsFilterPeriod;
use App\Statistics\Application\DTO\StatisticsFilterScope;
use App\Statistics\Application\DTO\StatisticsPeriodBounds;
use App\Statistics\Application\DTO\StatisticsScopeCriteria;
use App\Statistics\Application\Mapping\AllocationStatsHospitalTierProjectionCode;
use App\Statistics\CaseFlow\Application\CaseFlowDashboardService;
use App\Statistics\CaseFlow\Application\DTO\CaseFlowCriteria;
use App\Statistics\CaseFlow\Application\DTO\CaseFlowMode;
use App\Statistics\GeographicMap\Application\DTO\GeographicHospitalPin;
use App\Statistics\GeographicMap\Infrastructure\Query\GeographicDestinationCandidateQuery;
use App\Statistics\GeographicMap\Infrastructure\Query\GeographicDestinationHospitalRow;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * #2516: pins without figures come from the hospitals that can be a destination in the scope, read from `hospital`
 * without period, drawer filter or cases.
 *
 * Fixture: state S1 with area A1 and the hospitals Busy (10 cases from A1) and Quiet (no case); state S2 with Remote
 * (no case); Retired (S1, not participating) and Unmapped (S1, no coordinates) never get a pin.
 */
#[ResetDatabase]
final class CaseFlowDestinationCandidatesTest extends KernelTestCase
{
    use Factories;

    private User $creator;

    private State $stateOne;

    /** @var array<string, Hospital> */
    private array $hospitals = [];

    public function testQueryReadsParticipatingHospitalsWithCoordinates(): void
    {
        $this->seed();
        $query = self::getContainer()->get(GeographicDestinationCandidateQuery::class);

        self::assertSame(['Busy', 'Quiet', 'Remote'], $this->names($query->fetch(null)));
        self::assertSame(['Quiet'], $this->names($query->fetch([$this->id('Quiet'), $this->id('Retired')])));
        self::assertSame([], $query->fetch([]));

        $busy = $query->fetch([$this->id('Busy')])[0];
        self::assertSame(AllocationStatsHospitalTierProjectionCode::Full->value, $busy->tierCode);
        self::assertSame(0, $busy->caseCount);
        self::assertSame(51.0, $busy->lat);
    }

    public function testStateScopePinsHospitalsOutsideTheStateWithoutCases(): void
    {
        $this->seed();

        // State filters the origin on this page, so hospitals of other states are possible destinations too.
        $state = new CaseFlowCriteria(
            new StatisticsFilter(StatisticsFilterScope::State, null, null, StatisticsFilterPeriod::AllTime, stateId: (int) $this->stateOne->getId()),
            new StatisticsScopeCriteria([$this->id('Busy'), $this->id('Quiet')]),
            new StatisticsPeriodBounds(null),
            CaseFlowMode::SystemFlow,
        );
        self::assertSame(['Busy', 'Quiet', 'Remote'], $this->pinNames($state, []));
        // Administrators keep the pins of the filtered rows with figures.
        self::assertSame(['Busy'], $this->pinNames($state, null));
    }

    public function testScopeOfHospitalsPinsOnlyItsHospitals(): void
    {
        $this->seed();

        $cohort = new CaseFlowCriteria(
            new StatisticsFilter(StatisticsFilterScope::Public, null, null, StatisticsFilterPeriod::AllTime),
            new StatisticsScopeCriteria([$this->id('Busy'), $this->id('Quiet')]),
            new StatisticsPeriodBounds(null),
            CaseFlowMode::SystemFlow,
        );

        self::assertSame(['Busy', 'Quiet'], $this->pinNames($cohort, []));
    }

    /**
     * @param list<int>|null $ownHospitalIds
     *
     * @return list<string>
     */
    private function pinNames(CaseFlowCriteria $criteria, ?array $ownHospitalIds): array
    {
        $pins = self::getContainer()->get(CaseFlowDashboardService::class)->build($criteria, $ownHospitalIds)->destinationHospitals;

        return array_map(static fn (GeographicHospitalPin $pin): string => substr($pin->name, \strlen('CfCand')), $pins);
    }

    /**
     * @param list<GeographicDestinationHospitalRow> $rows
     *
     * @return list<string>
     */
    private function names(array $rows): array
    {
        return array_map(static fn (GeographicDestinationHospitalRow $row): string => substr($row->name, \strlen('CfCand')), $rows);
    }

    private function seed(): void
    {
        self::bootKernel();

        $this->creator = UserFactory::createOne(['username' => 'cf-cand-'.bin2hex(random_bytes(4))]);
        $this->stateOne = StateFactory::createOne(['name' => 'CfCandS1']);
        $stateTwo = StateFactory::createOne(['name' => 'CfCandS2']);
        $areaOne = DispatchAreaFactory::createOne(['name' => 'CfCandA1', 'state' => $this->stateOne]);
        $areaTwo = DispatchAreaFactory::createOne(['name' => 'CfCandA2', 'state' => $stateTwo]);
        SpecialityFactory::createOne(['name' => 'CfCandSpec']);
        DepartmentFactory::createOne(['name' => 'CfCandDept']);
        AssignmentFactory::createOne(['name' => 'CfCandAssign']);
        IndicationRawFactory::createOne(['name' => 'CfCandRaw', 'code' => 925_164]);

        $this->hospital('Busy', $areaOne);
        $this->hospital('Quiet', $areaOne);
        $this->hospital('Remote', $areaTwo);
        $this->hospital('Retired', $areaOne, participating: false);
        $this->hospital('Unmapped', $areaOne, latitude: null);

        $import = ImportFactory::createOne(['name' => 'CfCandImport', 'hospital' => $this->hospitals['Busy'], 'createdBy' => $this->creator]);
        AllocationFactory::createMany(10, [
            'import' => $import,
            'hospital' => $this->hospitals['Busy'],
            'state' => $this->stateOne,
            'dispatchArea' => $areaOne,
            'createdAt' => new \DateTimeImmutable('2026-04-01 09:00:00'),
            'arrivalAt' => new \DateTimeImmutable('2026-04-01 09:20:00'),
        ]);
        self::getContainer()->get(AllocationStatsProjectionRebuildInterface::class)->rebuildForImport($import->getId());
    }

    private function hospital(string $name, DispatchArea $area, bool $participating = true, ?float $latitude = 51.0): void
    {
        $this->hospitals[$name] = HospitalFactory::createOne([
            'name' => 'CfCand'.$name,
            'state' => $area->getState(),
            'dispatchArea' => $area,
            'owner' => $this->creator,
            'tier' => HospitalTier::FULL,
            'isParticipating' => $participating,
            'latitude' => $latitude,
            'longitude' => null === $latitude ? null : 9.0,
        ]);
    }

    private function id(string $name): int
    {
        return (int) $this->hospitals[$name]->getId();
    }
}
