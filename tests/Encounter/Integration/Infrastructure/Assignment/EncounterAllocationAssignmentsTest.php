<?php

declare(strict_types=1);

namespace App\Tests\Encounter\Integration\Infrastructure\Assignment;

use App\Allocation\Domain\Entity\Hospital;
use App\Encounter\Contract\Assignment\AssignmentKind;
use App\Encounter\Contract\Assignment\AssignmentRequest;
use App\Encounter\Contract\Assignment\EncounterAllocationAssignmentsInterface;
use App\Encounter\Contract\Assignment\EncounterAssignmentsInterface;
use App\Encounter\Contract\Assignment\EncounterBaseData;
use App\Import\Application\Service\ImportDeletionService;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\Enum\ImportType;
use App\Tests\Support\Encounter\EncounterDataFixtures;
use App\Tests\Support\Encounter\MatchingDataFixtures;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use Cois\Plugin\EdVisit\Application\Contract\MatchDeciderInterface;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * `encounter.allocation_id` is the effective assignment (#1300): the core service writes it, the ED matching
 * writes its history in `encounter_match` and the assignment in the same transaction.
 *
 * That deleting the ED import removes its empty encounter with the assignment is covered by
 * EncounterImportDeletionCleanupTest::testTheEmptyEncountersGoAndACorrectedFileIsLinkedCompletely.
 */
#[ResetDatabase]
final class EncounterAllocationAssignmentsTest extends KernelTestCase
{
    use EncounterDataFixtures;
    use Factories;
    use MatchingDataFixtures;

    private Hospital $hospital;

    private Import $ivena;

    private Import $ed;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->hospital = $this->encounterHospital();
        $this->ivena = $this->encounterImport($this->hospital, 'IVENA', ImportType::ALLOCATION);
        $this->ed = $this->encounterImport($this->hospital, 'ED');
    }

    public function testAnAutomaticLinkIsTheEncountersAssignment(): void
    {
        $allocation = (int) $this->allocationAt($this->hospital, $this->ivena, '10:00')->getId();
        $visit = $this->visitAt($this->hospital, $this->ed, '10:05');

        $this->matchDay($this->hospital);

        self::assertSame([$visit => $allocation], $this->assignments());
        self::assertSame($visit, $this->core()->encounterOfAllocation($allocation));
    }

    public function testAConfirmedChangeMovesTheAssignment(): void
    {
        // A at 10:00 is linked automatically to the visit at 10:05; the visit at 10:40 (a year older) stays a
        // weaker candidate.
        $allocation = (int) $this->allocationAt($this->hospital, $this->ivena, '10:00')->getId();
        $first = $this->visitAt($this->hospital, $this->ed, '10:05');
        $second = $this->visitAt($this->hospital, $this->ed, '10:40', age: 71);
        $this->matchDay($this->hospital);

        $replaced = $this->decider()->confirm((int) $this->hospital->getId(), $allocation, $second, $this->reviewer());

        self::assertSame($first, $replaced);
        self::assertSame([$second => $allocation], $this->assignments(), 'A change moves the assignment.');
        self::assertNotNull($this->connection()->fetchOne('SELECT allocation_assigned_by_id FROM encounter WHERE id = ?', [$second]));
    }

    public function testARejectedLinkFreesBothSides(): void
    {
        $allocation = (int) $this->allocationAt($this->hospital, $this->ivena, '10:00')->getId();
        $this->visitAt($this->hospital, $this->ed, '10:05');
        $second = $this->visitAt($this->hospital, $this->ed, '10:40', age: 71);
        $this->matchDay($this->hospital);
        $this->decider()->confirm((int) $this->hospital->getId(), $allocation, $second, $this->reviewer());

        $this->decider()->reject((int) $this->hospital->getId(), $allocation, $second, $this->reviewer());

        self::assertSame([], $this->assignments(), 'A rejected link frees both sides.');
    }

    public function testASwapOfTwoTakenAllocationsKeepsTheUniqueIndex(): void
    {
        $a = (int) $this->allocationAt($this->hospital, $this->ivena, '10:00')->getId();
        $b = (int) $this->allocationAt($this->hospital, $this->ivena, '14:00')->getId();
        $first = $this->visitAt($this->hospital, $this->ed, '10:05');
        $second = $this->visitAt($this->hospital, $this->ed, '14:05');
        $this->core()->apply([$first => $a, $second => $b], null);

        $this->connection()->transactional(function () use ($first, $second, $a, $b): void {
            $this->core()->apply([$first => $b, $second => $a], null);
        });

        self::assertSame([$first => $b, $second => $a], $this->assignments());
    }

    public function testAnUnchangedAssignmentKeepsItsTime(): void
    {
        $a = (int) $this->allocationAt($this->hospital, $this->ivena, '10:00')->getId();
        $first = $this->visitAt($this->hospital, $this->ed, '10:05');
        $this->core()->apply([$first => $a], null);
        $this->connection()->executeStatement("UPDATE encounter SET allocation_assigned_at = '2026-10-12 11:00:00' WHERE id = ?", [$first]);

        $this->core()->apply([$first => $a], null);

        self::assertSame('2026-10-12 11:00:00', $this->connection()->fetchOne('SELECT allocation_assigned_at FROM encounter WHERE id = ?', [$first]));
    }

    public function testATakenAllocationIsTakenAwayFromItsEncounter(): void
    {
        $a = (int) $this->allocationAt($this->hospital, $this->ivena, '10:00')->getId();
        $first = $this->visitAt($this->hospital, $this->ed, '10:05');
        $second = $this->visitAt($this->hospital, $this->ed, '10:30');
        $this->core()->apply([$first => $a], null);

        $this->core()->apply([$second => $a], null);

        self::assertSame([$second => $a], $this->assignments());
    }

    public function testDeletingTheIvenaImportKeepsTheEncounterWithoutAssignment(): void
    {
        $allocation = $this->allocationAt($this->hospital, $this->ivena, '10:00');
        $visit = $this->visitAt($this->hospital, $this->ed, '10:05');
        $this->matchDay($this->hospital);
        self::assertSame([$visit => (int) $allocation->getId()], $this->assignments());

        $this->deletionService()->delete($this->ivena);

        self::assertSame(1, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM encounter WHERE id = ?', [$visit]));
        self::assertSame([], $this->assignments());
    }

    public function testReprocessingTheIvenaImportRestoresAnUnambiguousAssignment(): void
    {
        $allocation = $this->allocationAt($this->hospital, $this->ivena, '10:00');
        $visit = $this->visitAt($this->hospital, $this->ed, '10:05');
        $this->matchDay($this->hospital);
        $this->connection()->executeStatement('UPDATE encounter SET allocation_id = NULL WHERE id = ?', [$visit]);
        $this->connection()->executeStatement("DELETE FROM encounter_match WHERE status = 'auto_accepted'");

        // Same allocation, recreated by the reprocess: the matcher links it again.
        $this->core()->releaseAllocationsOfImport((int) $this->ivena->getId());
        $this->matchDay($this->hospital);

        self::assertSame([$visit => (int) $allocation->getId()], $this->assignments());
    }

    /**
     * Deleting the ED import removes its empty encounter with the assignment (#1644), so a further record of the
     * allocation gets no stale encounter.
     */
    public function testAfterTheEdImportIsDeletedTheAllocationHasNoEncounter(): void
    {
        $allocation = (int) $this->allocationAt($this->hospital, $this->ivena, '10:00')->getId();
        $this->visitAt($this->hospital, $this->ed, '10:05');
        $this->matchDay($this->hospital);

        $this->deletionService()->delete($this->ed);

        self::assertNull($this->core()->encounterOfAllocation($allocation));
        $assignments = self::getContainer()->get(EncounterAssignmentsInterface::class);
        self::assertInstanceOf(EncounterAssignmentsInterface::class, $assignments);
        self::assertSame(AssignmentKind::NoCandidate, $assignments->find(new AssignmentRequest((int) $this->hospital->getId(), 1, $allocation))->kind);
    }

    public function testARecordOfAnAssignedAllocationGetsItsEncounter(): void
    {
        $allocation = (int) $this->allocationAt($this->hospital, $this->ivena, '10:00')->getId();
        $visit = $this->visitAt($this->hospital, $this->ed, '10:05');
        $this->matchDay($this->hospital);

        $encounter = $this->core()->encounterForAllocation($allocation, $this->stayBase());

        self::assertSame($visit, $encounter, 'The encounter the allocation is assigned to.');
    }

    public function testARecordOfAFreeAllocationGetsANewAssignedEncounter(): void
    {
        $allocation = (int) $this->allocationAt($this->hospital, $this->ivena, '10:00')->getId();
        $other = (int) $this->allocationAt($this->hospital, $this->ivena, '14:00')->getId();
        $visit = $this->visitAt($this->hospital, $this->ed, '10:05');
        $this->matchDay($this->hospital);

        $created = $this->core()->encounterForAllocation($other, $this->stayBase());

        self::assertNotSame($visit, $created);
        self::assertSame($created, $this->core()->encounterOfAllocation($other), 'Created and assigned in one step.');
        self::assertSame([$visit => $allocation, $created => $other], $this->assignments());
    }

    public function testAnAllocationHasAtMostOneEncounter(): void
    {
        $other = (int) $this->allocationAt($this->hospital, $this->ivena, '14:00')->getId();
        $created = $this->core()->encounterForAllocation($other, $this->stayBase());

        $again = $this->core()->encounterForAllocation($other, $this->stayBase());

        self::assertSame($created, $again, 'At most one encounter per allocation.');
    }

    private function stayBase(): EncounterBaseData
    {
        return new EncounterBaseData((int) $this->hospital->getId(), 1, hash('sha256', 'case-of-the-stay'), new \DateTimeImmutable('2026-10-12 14:20'), 70, 'F');
    }

    /**
     * @return array<int, int> allocation by encounter, assigned encounters only
     */
    private function assignments(): array
    {
        /** @var array<int|string, int|string> $rows */
        $rows = $this->connection()->fetchAllKeyValue('SELECT id, allocation_id FROM encounter WHERE allocation_id IS NOT NULL ORDER BY id');

        $result = [];
        foreach ($rows as $encounter => $allocation) {
            $result[(int) $encounter] = (int) $allocation;
        }

        return $result;
    }

    private function reviewer(): User
    {
        return UserFactory::createOne();
    }

    private function core(): EncounterAllocationAssignmentsInterface
    {
        $service = self::getContainer()->get(EncounterAllocationAssignmentsInterface::class);
        self::assertInstanceOf(EncounterAllocationAssignmentsInterface::class, $service);

        return $service;
    }

    private function decider(): MatchDeciderInterface
    {
        $service = self::getContainer()->get(MatchDeciderInterface::class);
        self::assertInstanceOf(MatchDeciderInterface::class, $service);

        return $service;
    }

    private function deletionService(): ImportDeletionService
    {
        $service = self::getContainer()->get(ImportDeletionService::class);
        self::assertInstanceOf(ImportDeletionService::class, $service);

        return $service;
    }

    private function connection(): Connection
    {
        return $this->encounterEntityManager()->getConnection();
    }
}
