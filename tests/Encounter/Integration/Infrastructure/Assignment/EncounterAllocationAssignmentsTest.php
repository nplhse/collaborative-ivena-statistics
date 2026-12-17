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
use App\Tests\Support\Encounter\EncounterAllocationFixtures;
use App\Tests\Support\Encounter\EncounterDataFixtures;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * `encounter.allocation_id` is the effective assignment (#1300), written by the core service. The encounters are
 * visits of the test schema `test_visit`. How the ED matching writes the assignment is tested in the ED visit plugin
 * (EdVisitAllocationAssignmentTest).
 */
#[ResetDatabase]
final class EncounterAllocationAssignmentsTest extends KernelTestCase
{
    use EncounterAllocationFixtures;
    use EncounterDataFixtures;
    use Factories;

    private Hospital $hospital;

    private Import $ivena;

    private Import $visits;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->hospital = $this->encounterHospital();
        $this->ivena = $this->encounterImport($this->hospital, 'IVENA', ImportType::ALLOCATION);
        $this->visits = $this->encounterImport($this->hospital, 'visits');
    }

    public function testASwapOfTwoTakenAllocationsKeepsTheUniqueIndex(): void
    {
        $a = (int) $this->allocationAt($this->hospital, $this->ivena, '10:00')->getId();
        $b = (int) $this->allocationAt($this->hospital, $this->ivena, '14:00')->getId();
        $first = $this->visit('10:05');
        $second = $this->visit('14:05');
        $this->core()->apply([$first => $a, $second => $b], null);

        $this->connection()->transactional(function () use ($first, $second, $a, $b): void {
            $this->core()->apply([$first => $b, $second => $a], null);
        });

        self::assertSame([$first => $b, $second => $a], $this->assignments());
    }

    public function testAnUnchangedAssignmentKeepsItsTime(): void
    {
        $a = (int) $this->allocationAt($this->hospital, $this->ivena, '10:00')->getId();
        $first = $this->visit('10:05');
        $this->core()->apply([$first => $a], null);
        $this->connection()->executeStatement("UPDATE encounter SET allocation_assigned_at = '2026-10-12 11:00:00' WHERE id = ?", [$first]);

        $this->core()->apply([$first => $a], null);

        self::assertSame('2026-10-12 11:00:00', $this->connection()->fetchOne('SELECT allocation_assigned_at FROM encounter WHERE id = ?', [$first]));
    }

    public function testATakenAllocationIsTakenAwayFromItsEncounter(): void
    {
        $a = (int) $this->allocationAt($this->hospital, $this->ivena, '10:00')->getId();
        $first = $this->visit('10:05');
        $second = $this->visit('10:30');
        $this->core()->apply([$first => $a], null);

        $this->core()->apply([$second => $a], null);

        self::assertSame([$second => $a], $this->assignments());
    }

    public function testDeletingTheIvenaImportKeepsTheEncounterWithoutAssignment(): void
    {
        $allocation = $this->allocationAt($this->hospital, $this->ivena, '10:00');
        $visit = $this->visit('10:05');
        $this->core()->apply([$visit => (int) $allocation->getId()], null);

        $this->deletionService()->delete($this->ivena);

        self::assertSame(1, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM encounter WHERE id = ?', [$visit]));
        self::assertSame([], $this->assignments());
    }

    public function testReleasingTheAllocationsOfAnImportFreesTheirEncounters(): void
    {
        $allocation = (int) $this->allocationAt($this->hospital, $this->ivena, '10:00')->getId();
        $visit = $this->visit('10:05');
        $this->core()->apply([$visit => $allocation], null);

        $this->core()->releaseAllocationsOfImport((int) $this->ivena->getId());

        self::assertSame([], $this->assignments());
        self::assertNull($this->connection()->fetchOne('SELECT allocation_assigned_at FROM encounter WHERE id = ?', [$visit]));
    }

    /**
     * Deleting the visit import removes its empty encounter with the assignment (#1644), so a further record of the
     * allocation gets no stale encounter.
     */
    public function testAfterTheVisitImportIsDeletedTheAllocationHasNoEncounter(): void
    {
        $allocation = (int) $this->allocationAt($this->hospital, $this->ivena, '10:00')->getId();
        $this->core()->apply([$this->visit('10:05') => $allocation], null);

        $this->deletionService()->delete($this->visits);

        self::assertNull($this->core()->encounterOfAllocation($allocation));
        $assignments = self::getContainer()->get(EncounterAssignmentsInterface::class);
        self::assertInstanceOf(EncounterAssignmentsInterface::class, $assignments);
        self::assertSame(AssignmentKind::NoCandidate, $assignments->find(new AssignmentRequest((int) $this->hospital->getId(), 1, $allocation))->kind);
    }

    public function testARecordOfAnAssignedAllocationGetsItsEncounter(): void
    {
        $allocation = (int) $this->allocationAt($this->hospital, $this->ivena, '10:00')->getId();
        $visit = $this->visit('10:05');
        $this->core()->apply([$visit => $allocation], null);

        $encounter = $this->core()->encounterForAllocation($allocation, $this->stayBase());

        self::assertSame($visit, $encounter, 'The encounter the allocation is assigned to.');
    }

    public function testARecordOfAFreeAllocationGetsANewAssignedEncounter(): void
    {
        $allocation = (int) $this->allocationAt($this->hospital, $this->ivena, '10:00')->getId();
        $other = (int) $this->allocationAt($this->hospital, $this->ivena, '14:00')->getId();
        $visit = $this->visit('10:05');
        $this->core()->apply([$visit => $allocation], null);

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

    /**
     * A visit of the test schema arriving on 12 October 2026 at $time (`HH:MM`), its own case.
     */
    private function visit(string $time): int
    {
        return $this->insertTestVisit($this->hospital, $this->visits, $time, $time, '2026-10-12 '.$time);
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

    private function core(): EncounterAllocationAssignmentsInterface
    {
        $service = self::getContainer()->get(EncounterAllocationAssignmentsInterface::class);
        self::assertInstanceOf(EncounterAllocationAssignmentsInterface::class, $service);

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
