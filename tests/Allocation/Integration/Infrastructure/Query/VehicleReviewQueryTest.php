<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Integration\Infrastructure\Query;

use App\Allocation\Application\FreeText\Extraction\FreeTextExtractionBackfill;
use App\Allocation\Application\FreeText\Review\VehicleReviewService;
use App\Allocation\Application\Security\VehicleReviewAttribute;
use App\Allocation\Domain\Entity\DispatchArea;
use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Domain\Entity\Vehicle;
use App\Allocation\Domain\Enum\VehicleReviewSegment;
use App\Allocation\Domain\Enum\VehicleType;
use App\Allocation\Infrastructure\Query\FreeText\VehicleReviewQuery;
use App\Allocation\Infrastructure\Query\OwnedHospitalsQuery;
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
    use FreeTextAllocationFixture;

    private User $owner;

    private Hospital $hospitalA;

    /** @var array<string, int> spelling => vehicle id */
    private array $ids = [];

    /** @var list<int> */
    private array $ownerHospitals = [];

    protected function setUp(): void
    {
        self::bootKernel();
        [$hospitalA, $hospitalB] = $this->createFreeTextBase(2);
        $this->hospitalA = $hospitalA;
        $this->owner = UserFactory::createOne();
        $this->owner->addHospital($hospitalA);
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
        $this->ownerHospitals = self::getContainer()->get(OwnedHospitalsQuery::class)->ownedHospitalIds((int) $this->owner->getId());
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

    /**
     * A no-code '3-83-1' in hospital A (assumed dispatch area of the fixture) is the same vehicle as MTK 3-83-1. Merged,
     * it leaves the worklist and its one occurrence counts for MTK 3-83-1: 2 + 1 = 3 for the owner, 3 + 1 = 4 for
     * administrators. Merging MTK 3-83-2 into the alias lands on MTK 3-83-1 too (aliases listed by occurrences, then id).
     * Unlinked, '3-83-1' is open again.
     */
    public function testMergedSpellingsCountForTheirCanonicalSpelling(): void
    {
        $this->allocationWithNotes('3-83-1', ['hospital' => $this->hospitalA]);
        /** @var FreeTextExtractionBackfill $backfill */
        $backfill = self::getContainer()->get(FreeTextExtractionBackfill::class);
        $backfill->run(100);
        $noCode = (int) $this->connection()->fetchOne("SELECT id FROM vehicle WHERE region_code IS NULL AND call_sign = '3-83-1'");
        $mtk = $this->ids['MTK 3-83-1'];

        self::assertSame([['id' => $mtk, 'label' => 'MTK 3-83-1', 'status' => 'proposed', 'occurrences' => 3]], $this->query()->mergeCandidates($noCode));
        self::assertSame([$mtk], $this->query()->findSpellings('MTK', '3-83-1'));
        self::assertSame([$noCode], $this->query()->findSpellings(null, '3-83-1'));

        $this->service()->merge($this->entityManager()->find(Vehicle::class, $noCode) ?? self::fail(), $this->vehicle('MTK 3-83-1'));
        $this->service()->merge($this->vehicle('MTK 3-83-2'), $this->entityManager()->find(Vehicle::class, $noCode) ?? self::fail());

        self::assertSame([['MTK', '3-83-1', 4], ['MTK', '3-82-1', 1]], $this->worklist($this->ownerHospitals));
        self::assertSame([['MTK', '3-83-1', 5], ['WM', '3-84-1', 3], ['MTK', '3-82-1', 1]], $this->worklist(null));
        self::assertSame(['proposed' => 2], $this->query()->countsByStatus($this->ownerHospitals));
        self::assertSame(['proposed' => 3], $this->query()->countsByStatus(null));
        self::assertSame([
            ['id' => $this->ids['MTK 3-83-2'], 'label' => 'MTK 3-83-2', 'occurrences' => 1],
            ['id' => $noCode, 'label' => '3-83-1', 'occurrences' => 1],
        ], $this->query()->aliasesOf($mtk));

        $this->service()->unlink($this->entityManager()->find(Vehicle::class, $noCode) ?? self::fail());
        self::assertContains([null, '3-83-1', 1], $this->worklist($this->ownerHospitals));
    }

    /**
     * Only hospital A names MTK 3-83-2. As an alias of WM 3-84-1, which only hospital B names, it brings the confirmed WM
     * 3-84-1 into the counts of A's owner, next to the open MTK 3-83-1 and MTK 3-82-1.
     */
    public function testASpellingCountsForTheOwnerWhenOnlyItsAliasOccursInTheirHospital(): void
    {
        $this->service()->merge($this->vehicle('MTK 3-83-2'), $this->vehicle('WM 3-84-1'));
        $this->service()->confirm($this->vehicle('WM 3-84-1'), VehicleType::RTW, null);

        self::assertSame(['confirmed' => 1, 'proposed' => 2], $this->sorted($this->query()->countsByStatus($this->ownerHospitals)));
    }

    /**
     * For a no-code '3-83-1' in the assumed dispatch area of hospital A, KB 3-83-1 of the same dispatch area (1
     * occurrence) comes before MTK 3-83-1 without a dispatch area (3 occurrences).
     */
    public function testMergeCandidatesOfTheSameDispatchAreaComeFirst(): void
    {
        $this->allocationWithNotes('3-83-1', ['hospital' => $this->hospitalA]);
        $this->allocationWithNotes('KB 3-83-1', ['hospital' => $this->hospitalA]);
        /** @var FreeTextExtractionBackfill $backfill */
        $backfill = self::getContainer()->get(FreeTextExtractionBackfill::class);
        $backfill->run(100);
        $noCode = (int) $this->connection()->fetchOne("SELECT id FROM vehicle WHERE region_code IS NULL AND call_sign = '3-83-1'");
        $this->connection()->executeStatement(
            "UPDATE vehicle SET dispatch_area_id = (SELECT dispatch_area_id FROM vehicle WHERE id = :noCode) WHERE region_code = 'KB'",
            ['noCode' => $noCode],
        );
        $kb = (int) $this->connection()->fetchOne("SELECT id FROM vehicle WHERE region_code = 'KB'");

        self::assertSame(
            [[$kb, 'KB 3-83-1', 1], [$this->ids['MTK 3-83-1'], 'MTK 3-83-1', 3]],
            array_map(static fn (array $c): array => [$c['id'], $c['label'], $c['occurrences']], $this->query()->mergeCandidates($noCode)),
        );
    }

    /**
     * MTK 3-83-2 is an alias of MTK 3-83-1. Merging MTK 3-83-1 into a no-code '3-83-1' takes its alias along: both are
     * then aliases of the no-code spelling, aliases stay one level deep.
     */
    public function testMergingASpellingTakesItsAliasesAlong(): void
    {
        $this->allocationWithNotes('3-83-1', ['hospital' => $this->hospitalA]);
        /** @var FreeTextExtractionBackfill $backfill */
        $backfill = self::getContainer()->get(FreeTextExtractionBackfill::class);
        $backfill->run(100);
        $noCode = (int) $this->connection()->fetchOne("SELECT id FROM vehicle WHERE region_code IS NULL AND call_sign = '3-83-1'");

        $this->service()->merge($this->vehicle('MTK 3-83-2'), $this->vehicle('MTK 3-83-1'));
        $this->service()->merge($this->vehicle('MTK 3-83-1'), $this->entityManager()->find(Vehicle::class, $noCode) ?? self::fail());

        self::assertSame(['MTK 3-83-1', 'MTK 3-83-2'], array_column($this->query()->aliasesOf($noCode), 'label'));
    }

    public function testASpellingIsNotMergedIntoItsOwnAlias(): void
    {
        $this->service()->merge($this->vehicle('MTK 3-83-2'), $this->vehicle('MTK 3-83-1'));

        $this->expectException(\DomainException::class);
        $this->service()->merge($this->vehicle('MTK 3-83-1'), $this->vehicle('MTK 3-83-2'));
    }

    public function testCorrectionsAreForAdministratorsAndAliasesAreNotDecided(): void
    {
        $voter = self::getContainer()->get(VehicleReviewVoter::class);
        self::assertInstanceOf(VehicleReviewVoter::class, $voter);
        $owner = new UsernamePasswordToken($this->owner, 'main', $this->owner->getRoles());
        $admin = UserFactory::createOne(['roles' => [UserRole::USER, UserRole::ADMIN]]);
        $adminToken = new UsernamePasswordToken($admin, 'main', $admin->getRoles());

        self::assertSame(VoterInterface::ACCESS_DENIED, $voter->vote($owner, $this->vehicle('MTK 3-83-1'), [VehicleReviewAttribute::CORRECT]));
        self::assertSame(VoterInterface::ACCESS_GRANTED, $voter->vote($adminToken, $this->vehicle('MTK 3-83-1'), [VehicleReviewAttribute::CORRECT]));

        $this->service()->merge($this->vehicle('MTK 3-83-2'), $this->vehicle('MTK 3-83-1'));
        self::assertSame(VoterInterface::ACCESS_DENIED, $voter->vote($adminToken, $this->vehicle('MTK 3-83-2'), [VehicleReviewAttribute::DECIDE]));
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
