<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Tests\Integration\Infrastructure\Matching;

use App\Allocation\Domain\Entity\Hospital;
use App\Encounter\Contract\Assignment\EncounterAllocationAssignmentsInterface;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\Enum\ImportType;
use App\Tests\Support\Encounter\EncounterDataFixtures;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use Cois\Plugin\EdVisit\Application\Contract\MatchDeciderInterface;
use Cois\Plugin\EdVisit\Tests\Support\MatchingDataFixtures;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * The ED matching writes its history in `encounter_match` and the effective assignment `encounter.allocation_id`
 * in the same transaction (#1300). Moved from the core EncounterAllocationAssignmentsTest (#2714), which covers the
 * core service itself.
 */
#[ResetDatabase]
final class EdVisitAllocationAssignmentTest extends KernelTestCase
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

    private function connection(): Connection
    {
        return $this->encounterEntityManager()->getConnection();
    }
}
