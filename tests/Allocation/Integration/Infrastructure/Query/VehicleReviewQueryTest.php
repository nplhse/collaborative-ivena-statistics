<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Integration\Infrastructure\Query;

use App\Allocation\Application\FreeText\Extraction\FreeTextExtractionBackfill;
use App\Allocation\Application\FreeText\Review\VehicleReviewService;
use App\Allocation\Application\Security\VehicleReviewAttribute;
use App\Allocation\Domain\Entity\DispatchArea;
use App\Allocation\Domain\Entity\Vehicle;
use App\Allocation\Domain\Enum\VehicleReviewSegment;
use App\Allocation\Domain\Enum\VehicleType;
use App\Allocation\Infrastructure\Query\FreeText\VehicleReviewQuery;
use App\Allocation\Infrastructure\Security\Voter\VehicleReviewVoter;
use App\Tests\Support\Allocation\FreeTextAllocationFixture;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use App\User\Domain\Security\UserRole;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Security\Core\Authentication\Token\NullToken;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * Vehicle review reads, permissions and decisions on a small invented fixture (ADR 054).
 *
 * Fixture, in allocation order: hospital A (owned by the owner) has 'MTK 3-83-1' twice, 'MTK 3-83-2' and
 * 'NEF MTK 3-82-1'; hospital B (no owner) has 'MTK 3-83-1' and 'WM 3-84-1' three times. Four spellings in all.
 * The owner sees the three MTK spellings with A's counts only: 3-83-1 (2), 3-83-2 (1), 3-82-1 (1). WM stays hidden.
 * Administrators see all four with all counts: MTK 3-83-1 (3), WM 3-84-1 (3), 3-83-2 (1), 3-82-1 (1).
 */
#[ResetDatabase]
final class VehicleReviewQueryTest extends KernelTestCase
{
    use Factories;
    use FreeTextAllocationFixture;

    private User $owner;

    /** @var array<string, int> spelling => vehicle id */
    private array $ids = [];

    /** @var list<int> */
    private array $ownerHospitals = [];

    protected function setUp(): void
    {
        self::bootKernel();
        [$hospitalA, $hospitalB] = $this->createFreeTextBase(2);
        $this->owner = UserFactory::createOne();
        $hospitalA->setOwner($this->owner);
        $this->entityManager()->flush();

        foreach (['MTK 3-83-1', 'MTK 3-83-1', 'MTK 3-83-2', 'NEF MTK 3-82-1'] as $notes) {
            $this->allocationWithNotes($notes, ['hospital' => $hospitalA]);
        }
        foreach (['MTK 3-83-1', 'WM 3-84-1', 'WM 3-84-1', 'WM 3-84-1'] as $notes) {
            $this->allocationWithNotes($notes, ['hospital' => $hospitalB]);
        }

        /** @var FreeTextExtractionBackfill $backfill */
        $backfill = self::getContainer()->get(FreeTextExtractionBackfill::class);
        $backfill->run(100);

        foreach ($this->connection()->fetchAllAssociative("SELECT id, region_code || ' ' || call_sign AS spelling FROM vehicle") as $row) {
            $this->ids[(string) $row['spelling']] = (int) $row['id'];
        }
        $this->ownerHospitals = $this->query()->ownedHospitalIds((int) $this->owner->getId());
    }

    public function testTheOwnerSeesOnlySpellingsOfOwnHospitalsWithTheirCounts(): void
    {
        self::assertCount(1, $this->ownerHospitals);
        self::assertSame(
            [['MTK', '3-83-1', 2], ['MTK', '3-83-2', 1], ['MTK', '3-82-1', 1]],
            $this->worklist($this->ownerHospitals),
        );
        self::assertSame(['proposed' => 3], $this->query()->countsByStatus($this->ownerHospitals));
    }

    public function testAdministratorsSeeAllSpellingsWithAllCounts(): void
    {
        self::assertSame(
            [['MTK', '3-83-1', 3], ['WM', '3-84-1', 3], ['MTK', '3-83-2', 1], ['MTK', '3-82-1', 1]],
            $this->worklist(null),
        );
        self::assertSame(['proposed' => 4], $this->query()->countsByStatus(null));
    }

    public function testTheWorklistSortsByCallSignOrCodeAndSearches(): void
    {
        self::assertSame(['3-82-1', '3-83-1', '3-83-2', '3-84-1'], $this->callSigns('callSign', 'asc', null));
        self::assertSame(['3-82-1', '3-83-1', '3-83-2', '3-84-1'], $this->callSigns('regionCode', 'asc', null));
        self::assertSame(['3-84-1'], $this->callSigns('occurrences', 'desc', 'wm'));
    }

    public function testDetailsOfASpelling(): void
    {
        $id = $this->ids['MTK 3-82-1'];

        self::assertSame(1, $this->query()->occurrences($id, $this->ownerHospitals));
        self::assertSame(['nef' => 1], $this->query()->prefixCounts($id, $this->ownerHospitals));
        self::assertSame(['' => 2], $this->query()->prefixCounts($this->ids['MTK 3-83-1'], $this->ownerHospitals));
        self::assertCount(1, $this->query()->allocationDispatchAreas($id, $this->ownerHospitals));
        self::assertSame(1, $this->query()->allocationDispatchAreas($id, $this->ownerHospitals)[0]['occurrences']);
        self::assertCount(2, $this->query()->sampleAllocations($this->ids['MTK 3-83-1'], $this->ownerHospitals));
        self::assertSame(0, $this->query()->occurrences($this->ids['WM 3-84-1'], $this->ownerHospitals));
    }

    public function testNextOpenFollowsTheWorklistOrder(): void
    {
        self::assertSame($this->ids['MTK 3-83-1'], $this->query()->nextOpen($this->ownerHospitals, null, null));
        self::assertSame($this->ids['MTK 3-83-2'], $this->query()->nextOpen($this->ownerHospitals, null, $this->ids['MTK 3-83-1']));
        self::assertSame($this->ids['MTK 3-82-1'], $this->query()->nextOpen($this->ownerHospitals, null, $this->ids['MTK 3-83-2']));
        self::assertNull($this->query()->nextOpen($this->ownerHospitals, null, $this->ids['MTK 3-82-1']));
        self::assertSame($this->ids['MTK 3-82-1'], $this->query()->nextOpen($this->ownerHospitals, '3-82', null));
    }

    /**
     * The bulk option for MTK: an administrator reaches all three open MTK spellings without dispatch area; the owner
     * the same three, since they all occur in hospital A. Confirming MTK 3-83-1 with the others' ids sets the dispatch
     * area on 3-83-2 and 3-82-1; they stay open. The code then has one confirmed spelling in one dispatch area.
     */
    public function testConfirmingWithTheBulkOptionSetsTheDispatchAreaForOpenSpellingsOfTheCode(): void
    {
        $area = $this->entityManager()->getRepository(DispatchArea::class)->findOneBy([]);
        self::assertInstanceOf(DispatchArea::class, $area);
        $all = [$this->ids['MTK 3-83-1'], $this->ids['MTK 3-83-2'], $this->ids['MTK 3-82-1']];
        self::assertSame($all, $this->query()->openWithoutDispatchAreaOfCode('MTK', null));
        self::assertSame($all, $this->query()->openWithoutDispatchAreaOfCode('MTK', $this->ownerHospitals));
        self::assertSame([], $this->query()->openWithoutDispatchAreaOfCode('WM', $this->ownerHospitals));

        $applied = $this->service()->confirm($this->vehicle('MTK 3-83-1'), VehicleType::RTW, $area, $all);

        self::assertSame(2, $applied);
        self::assertSame([], $this->query()->openWithoutDispatchAreaOfCode('MTK', null));
        self::assertSame([['id' => (int) $area->getId(), 'name' => (string) $area->getName(), 'vehicles' => 1]], $this->query()->confirmedDispatchAreasOfCode('MTK'));
        self::assertSame(['confirmed' => 1, 'proposed' => 2], $this->sorted($this->query()->countsByStatus($this->ownerHospitals)));
        self::assertSame([['MTK', '3-83-1', 2]], $this->worklist($this->ownerHospitals, VehicleReviewSegment::Confirmed));
    }

    /**
     * MTK 3-83-1 occurs in hospital B too; B's only other spelling is WM. An owner of B alone would reach MTK 3-83-1 but
     * not 3-83-2 or 3-82-1, which only hospital A names.
     */
    public function testTheBulkOptionOfAnOwnerReachesOnlySpellingsOfOwnHospitals(): void
    {
        $hospitalB = (int) $this->connection()->fetchOne('SELECT id FROM hospital WHERE id <> :a ORDER BY id LIMIT 1', ['a' => $this->ownerHospitals[0]]);

        self::assertSame([$this->ids['MTK 3-83-1']], $this->query()->openWithoutDispatchAreaOfCode('MTK', [$hospitalB]));
    }

    public function testConfirmingWithUnknownDispatchAreaLeavesTheOthersUntouched(): void
    {
        $applied = $this->service()->confirm($this->vehicle('MTK 3-83-1'), VehicleType::RTW, null, [$this->ids['MTK 3-83-2']]);

        self::assertSame(0, $applied);
        self::assertSame([], $this->query()->confirmedDispatchAreasOfCode('MTK'));
        self::assertCount(2, $this->query()->openWithoutDispatchAreaOfCode('MTK', null));
    }

    public function testRejectingMovesTheSpellingToTheRejectedTab(): void
    {
        $this->service()->reject($this->vehicle('MTK 3-83-2'));

        self::assertSame([['MTK', '3-83-2', 1]], $this->worklist($this->ownerHospitals, VehicleReviewSegment::Rejected));
    }

    public function testPermissions(): void
    {
        $voter = self::getContainer()->get(VehicleReviewVoter::class);
        self::assertInstanceOf(VehicleReviewVoter::class, $voter);
        $owner = new UsernamePasswordToken($this->owner, 'main', $this->owner->getRoles());
        $stranger = UserFactory::createOne();
        $strangerToken = new UsernamePasswordToken($stranger, 'main', $stranger->getRoles());
        $admin = UserFactory::createOne(['roles' => [UserRole::USER, UserRole::ADMIN]]);
        $adminToken = new UsernamePasswordToken($admin, 'main', $admin->getRoles());

        self::assertSame(VoterInterface::ACCESS_GRANTED, $voter->vote($owner, null, [VehicleReviewAttribute::VIEW]));
        self::assertSame(VoterInterface::ACCESS_DENIED, $voter->vote($strangerToken, null, [VehicleReviewAttribute::VIEW]));
        self::assertSame(VoterInterface::ACCESS_GRANTED, $voter->vote($adminToken, null, [VehicleReviewAttribute::VIEW]));

        self::assertSame(VoterInterface::ACCESS_GRANTED, $voter->vote($owner, $this->vehicle('MTK 3-83-1'), [VehicleReviewAttribute::DECIDE]));
        self::assertSame(VoterInterface::ACCESS_DENIED, $voter->vote($owner, $this->vehicle('WM 3-84-1'), [VehicleReviewAttribute::DECIDE]));
        self::assertSame(VoterInterface::ACCESS_GRANTED, $voter->vote($adminToken, $this->vehicle('WM 3-84-1'), [VehicleReviewAttribute::DECIDE]));

        $this->service()->reject($this->vehicle('WM 3-84-1'));
        self::assertSame(VoterInterface::ACCESS_DENIED, $voter->vote($adminToken, $this->vehicle('WM 3-84-1'), [VehicleReviewAttribute::DECIDE]));
        self::assertSame(VoterInterface::ACCESS_DENIED, $voter->vote(new NullToken(), null, [VehicleReviewAttribute::VIEW]));
    }

    public function testAnOwnerWithoutHospitalsReachesNothing(): void
    {
        self::assertSame([], $this->query()->countsByStatus([]));
        self::assertFalse($this->query()->hasLinksInHospitals($this->ids['MTK 3-83-1'], []));
    }

    /**
     * @param list<int>|null $hospitalIds
     *
     * @return list<array{string|null, string, int}>
     */
    private function worklist(?array $hospitalIds, VehicleReviewSegment $segment = VehicleReviewSegment::Open): array
    {
        $rows = $this->query()->worklist($segment, null, 'occurrences', 'desc', $hospitalIds)->executeQuery()->fetchAllAssociative();

        return array_map(
            static fn (array $row): array => [null === $row['region_code'] ? null : (string) $row['region_code'], (string) $row['call_sign'], (int) $row['occurrences']],
            $rows,
        );
    }

    /**
     * @return list<string>
     */
    private function callSigns(string $sortBy, string $orderBy, ?string $search): array
    {
        return array_map(
            static fn (array $row): string => (string) $row['call_sign'],
            $this->query()->worklist(VehicleReviewSegment::Open, $search, $sortBy, $orderBy, null)->executeQuery()->fetchAllAssociative(),
        );
    }

    /**
     * @param array<string, int> $counts
     *
     * @return array<string, int>
     */
    private function sorted(array $counts): array
    {
        ksort($counts);

        return $counts;
    }

    private function vehicle(string $spelling): Vehicle
    {
        $vehicle = $this->entityManager()->find(Vehicle::class, $this->ids[$spelling]);
        self::assertInstanceOf(Vehicle::class, $vehicle);

        return $vehicle;
    }

    private function query(): VehicleReviewQuery
    {
        /** @var VehicleReviewQuery $query */
        $query = self::getContainer()->get(VehicleReviewQuery::class);

        return $query;
    }

    private function service(): VehicleReviewService
    {
        /** @var VehicleReviewService $service */
        $service = self::getContainer()->get(VehicleReviewService::class);

        return $service;
    }

    private function entityManager(): EntityManagerInterface
    {
        /** @var EntityManagerInterface $em */
        $em = self::getContainer()->get(EntityManagerInterface::class);

        return $em;
    }

    private function connection(): Connection
    {
        /** @var Connection $connection */
        $connection = self::getContainer()->get(Connection::class);

        return $connection;
    }
}
