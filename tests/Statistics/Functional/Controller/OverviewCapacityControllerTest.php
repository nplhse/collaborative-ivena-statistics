<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Functional\Controller;

use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\SpecialityFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Domain\Enum\ImportStatus;
use App\Import\Domain\Enum\ImportType;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Tests\Statistics\Support\InsertsProjectionRowsTrait;
use App\Tests\Statistics\Support\RebuildsClosureAnalysis;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use App\User\Domain\Security\UserRole;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * Forced allocations and closures on the overview (#3199). "Now" is 15 July 2026.
 *
 * The viewer's hospital has 4 allocations in the first half of 2026, 1 of them forced (25 %), and closure imports for
 * February and April. February has a closure of 2 hours, April one of 3 hours.
 */
#[ResetDatabase]
final class OverviewCapacityControllerTest extends WebTestCase
{
    use ClockSensitiveTrait;
    use InsertsProjectionRowsTrait;
    use RebuildsClosureAnalysis;

    private const string FORCED = '[data-testid="stats-overview-capacity-forced-count"]';

    private const string FORCED_COMPARED = '[data-testid="stats-overview-capacity-forced_allocations"]';

    private const string CLOSURES = '[data-testid="stats-overview-capacity-closure-count"]';

    private const string PERIOD = 'period=year&year=2026';

    private KernelBrowser $client;

    private Hospital $hospital;

    #[\Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        self::mockTime(new \DateTimeImmutable('2026-07-15 10:00:00'));
        $viewer = UserFactory::createOne(['roles' => [UserRole::USER, UserRole::PARTICIPANT], 'locale' => 'en']);
        $this->hospital = $this->hospital($viewer);
        foreach (['2026-01-10' => false, '2026-02-10' => true, '2026-03-10' => false, '2026-04-10' => false] as $day => $forced) {
            $this->insertAllocations($day, 1, $forced);
        }
        $this->client->loginUser($viewer);
    }

    public function testTheOwnHospitalShowsForcedAllocationsAndItsClosures(): void
    {
        $this->seedClosures();

        $crawler = $this->request('scope=hospital&hospital='.$this->hospital->getId());

        self::assertSelectorTextSame(self::FORCED.' .h1', '1');
        self::assertSelectorTextSame('[data-testid="stats-overview-capacity-forced-share"] .h1', '25%');
        self::assertSelectorTextSame(self::CLOSURES.' .h1', '2');
        self::assertSelectorTextSame('[data-testid="stats-overview-capacity-closed-time"] .h1', "5\u{a0}h");
        self::assertSelectorTextSame('[data-testid="stats-overview-capacity-coverage"]', 'Data for 2 of 6 months');
        $payload = json_decode((string) $crawler->filter('[data-controller="closure-analytics-charts"]')->attr('data-closure-analytics-charts-payload-value'), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame(['2026-01', '2026-02', '2026-03', '2026-04', '2026-05', '2026-06'], $payload['timeSeries']['labels']);
        // A month without an import has no value; it is not a month without closures.
        self::assertSame([null, 2, null, 3, null, null], $payload['timeSeries']['closedHours']);
    }

    /**
     * The year 2026 runs until 15 July, so it is compared with 1 January to 15 July 2025: 40 allocations, 4 of them
     * forced (10 %). The forced allocation of August 2025 is outside that span. 2026 has 24 allocations, 6 forced (25 %).
     */
    public function testWithoutAClosureImportForcedAllocationsAreComparedWithTheSameSpanOfThePreviousYear(): void
    {
        $importId = $this->allocationImport('2025-01-01', '2026-07-15');
        $this->insertAllocations('2025-03-10', 36, false, $importId);
        $this->insertAllocations('2025-03-11', 4, true, $importId);
        $this->insertAllocations('2025-08-10', 1, true, $importId);
        $this->insertAllocations('2026-03-11', 15, false, $importId);
        $this->insertAllocations('2026-03-12', 5, true, $importId);

        $this->request('scope=hospital&hospital='.$this->hospital->getId());

        self::assertSelectorNotExists(self::CLOSURES);
        self::assertSelectorTextContains('[data-testid="stats-overview-capacity-forced_allocations"] .h2', '+2');
        self::assertSelectorTextContains('[data-testid="stats-overview-capacity-forced_allocation_share"] .h2', '+15.0 pp');
    }

    /**
     * The import starts in March 2025, so January and February 2025 are missing (#3297).
     */
    public function testForcedAllocationsAreNotComparedWithAPreviousYearThatLacksMonths(): void
    {
        $importId = $this->allocationImport('2025-03-01', '2026-07-15');
        $this->insertAllocations('2025-03-10', 36, false, $importId);
        $this->insertAllocations('2025-03-11', 4, true, $importId);
        $this->insertAllocations('2026-03-11', 20, false, $importId);

        $this->request('scope=hospital&hospital='.$this->hospital->getId());

        self::assertSelectorTextSame('[data-testid="stats-overview-capacity-forced_allocations"] .h2', '1');
        self::assertSelectorTextNotContains('[data-testid="stats-overview-capacity-forced_allocations"]', '4');
    }

    public function testAllTimeHasNoPreviousPeriodToCompareWith(): void
    {
        $this->client->request(Request::METHOD_GET, '/statistics/overview/capacity?period=all&scope=hospital&hospital='.$this->hospital->getId());

        self::assertSelectorTextSame('[data-testid="stats-overview-capacity-forced_allocations"] .h2', '1');
    }

    /**
     * Closures have no patient. Next to filtered allocations they would show another population.
     */
    public function testAnActiveFilterDrawerLeavesTheClosuresOut(): void
    {
        $this->seedClosures();

        $this->request('scope=hospital&hospital='.$this->hospital->getId().'&urgency=1');

        self::assertSelectorExists(self::FORCED_COMPARED);
        self::assertSelectorNotExists(self::CLOSURES);
    }

    /**
     * Closure Analytics shows the own hospitals in a public scope; the overview must not mix them into public figures.
     */
    public function testAPublicScopeShowsNoClosuresEvenOfTheOwnHospital(): void
    {
        $this->seedClosures();
        $this->client->loginUser(UserFactory::createOne(['roles' => [UserRole::USER, UserRole::ADMIN], 'locale' => 'en']));

        $this->request('scope=public');

        self::assertSelectorExists(self::FORCED_COMPARED);
        self::assertSelectorNotExists(self::CLOSURES);
    }

    private function request(string $scope): Crawler
    {
        $crawler = $this->client->request(Request::METHOD_GET, '/statistics/overview/capacity?'.self::PERIOD.'&'.$scope);
        self::assertResponseIsSuccessful();

        return $crawler;
    }

    private function insertAllocations(string $day, int $count, bool $forced, ?int $importId = null): void
    {
        for ($i = 0; $i < $count; ++$i) {
            $this->insertProjectionRow($day.' 10:00:00', [
                'hospital_id' => (int) $this->hospital->getId(),
                'dispatch_area_id' => (int) $this->hospital->getDispatchArea()?->getId(),
                'state_id' => (int) $this->hospital->getState()?->getId(),
                'department_was_closed' => $forced,
                ...(null === $importId ? [] : ['import_id' => $importId]),
            ]);
        }
    }

    private function allocationImport(string $from, string $toExclusive): int
    {
        return (int) ImportFactory::createOne([
            'hospital' => $this->hospital,
            'createdBy' => $this->hospital->getOwner(),
            'type' => ImportType::ALLOCATION,
            'status' => ImportStatus::COMPLETED,
            'exportStartsAt' => new \DateTimeImmutable($from),
            'exportEndsAt' => new \DateTimeImmutable($toExclusive),
        ])->getId();
    }

    private function hospital(User $owner): Hospital
    {
        $state = StateFactory::createOne();

        return HospitalFactory::createOne([
            'state' => $state,
            'dispatchArea' => DispatchAreaFactory::createOne(['state' => $state]),
            'owner' => $owner,
            'createdBy' => $owner,
        ]);
    }

    private function seedClosures(): void
    {
        $speciality = SpecialityFactory::createOne();
        $department = DepartmentFactory::createOne();
        // The export of February ends at the start of March, which is not part of it. The failed import of May has no data.
        foreach ([['2026-02-10 10:00', '2026-02-10 12:00', '2026-03-01 00:00', ImportStatus::COMPLETED], ['2026-04-10 10:00', '2026-04-10 13:00', '2026-04-20 00:00', ImportStatus::COMPLETED], ['2026-05-10 10:00', null, '2026-05-20 00:00', ImportStatus::FAILED]] as [$start, $end, $exportEnd, $status]) {
            $import = ImportFactory::createOne([
                'hospital' => $this->hospital,
                'createdBy' => $this->hospital->getOwner(),
                'type' => ImportType::CLOSURE,
                'status' => $status,
                'exportStartsAt' => new \DateTimeImmutable($start),
                'exportEndsAt' => new \DateTimeImmutable($exportEnd),
            ]);
            if (null === $end) {
                continue;
            }
            self::getContainer()->get(Connection::class)->insert('closure_interval', [
                'hospital_id' => $this->hospital->getId(),
                'import_id' => $import->getId(),
                'speciality_id' => $speciality->getId(),
                'department_id' => $department->getId(),
                'starts_at' => $start,
                'ends_at' => $end,
                'care_level' => 'emergency',
                'reason' => 'no_bed_capacity',
                'facility_kind' => 'clinic',
                'closure_unit' => 'Unit',
                'source_group_id' => 'group '.$start,
                'source_recorded_at' => $start,
                'source_changed_at' => $start,
            ]);
        }
        $this->rebuildClosureAnalysis();
    }
}
