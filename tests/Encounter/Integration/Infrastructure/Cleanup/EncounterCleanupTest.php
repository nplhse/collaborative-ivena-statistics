<?php

declare(strict_types=1);

namespace App\Tests\Encounter\Integration\Infrastructure\Cleanup;

use App\Allocation\Domain\Entity\Hospital;
use App\Encounter\Application\Cleanup\EncounterCleanupResult;
use App\Encounter\Application\Contract\EncounterCleanupInterface;
use App\Encounter\Application\Message\CleanUpEncountersMessage;
use App\Encounter\Contract\Assignment\EncounterHospitalLockInterface;
use App\Encounter\Infrastructure\Cleanup\EncounterCleanup;
use App\Import\Domain\Enum\ImportType;
use App\Tests\Support\Encounter\AttachedRecordFixtures;
use App\Tests\Support\Encounter\EncounterDataFixtures;
use App\Tests\Support\Encounter\MatchingDataFixtures;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * EncounterCleanup removes encounters without clinical records (#1300, ADR 037). Visit A at 10:05 is linked to
 * allocation X; the encounters "empty" and "empty with X2" have no record (the second still carries allocation X2).
 *
 * The console command is tested in tests/Encounter/Functional/Command/CleanUpEncountersCommandTest, the job_run
 * name of the scheduled job in tests/Encounter/Unit/Infrastructure/Scheduler/EncounterScheduleContributionTest,
 * the wait for a write holding the hospital lock in EncounterCleanupHospitalLockTest.
 */
#[ResetDatabase]
final class EncounterCleanupTest extends KernelTestCase
{
    use AttachedRecordFixtures;
    use EncounterDataFixtures;
    use Factories;
    use MatchingDataFixtures;

    private Hospital $hospital;

    /** @var array<string, int> */
    private array $encounters = [];

    private int $allocationX2;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->hospital = $this->encounterHospital();
        $ivena = $this->encounterImport($this->hospital, 'IVENA', ImportType::ALLOCATION);
        $this->allocationAt($this->hospital, $ivena, '10:00');
        $this->allocationX2 = (int) $this->allocationAt($this->hospital, $ivena, '18:00')->getId();
        $this->encounters['A'] = $this->visitAt($this->hospital, $this->encounterImport($this->hospital, 'ED'), '10:05');
        $this->matchDay($this->hospital);
        $this->encounters['empty'] = $this->emptyEncounter('empty');
        $this->encounters['empty with X2'] = $this->emptyEncounter('empty-x2', $this->allocationX2);
    }

    public function testEncountersWithoutRecordsGoAlsoWithAnAssignment(): void
    {
        $result = $this->cleanup()->run((int) $this->hospital->getId());

        self::assertEquals(new EncounterCleanupResult(hospitals: 1, removed: 2, removedWithAssignment: 1), $result);
        self::assertSame([$this->encounters['A']], $this->remainingEncounters());
        self::assertSame(1, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM allocation WHERE id = ?', [$this->allocationX2]), 'The IVENA allocation stays.');
    }

    public function testARecordOfAnotherSchemaKeepsItsEncounter(): void
    {
        $this->createAttachedRecordTable();
        $this->attachRecord($this->encounters['empty'], (int) $this->encounterImport($this->hospital, 'other', ImportType::ALLOCATION)->getId());

        $result = $this->cleanup()->run();

        self::assertSame(1, $result->removed);
        self::assertSame([$this->encounters['A'], $this->encounters['empty']], $this->remainingEncounters());
    }

    public function testTheMatchingHistoryOfARemovedEncounterGoesWithIt(): void
    {
        $this->connection()->executeStatement('DELETE FROM ed_visit WHERE encounter_id = ?', [$this->encounters['A']]);
        self::assertSame(1, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM encounter_match WHERE encounter_id = ?', [$this->encounters['A']]));

        $this->cleanup()->run();

        self::assertSame([], $this->remainingEncounters());
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM encounter_match'));
    }

    public function testTheScheduledMessageRunsTheCleanup(): void
    {
        $bus = self::getContainer()->get(MessageBusInterface::class);
        self::assertInstanceOf(MessageBusInterface::class, $bus);

        $bus->dispatch(new CleanUpEncountersMessage());

        self::assertSame([$this->encounters['A']], $this->remainingEncounters());
    }

    public function testAHospitalIsSkippedWhenAForeignKeyStillRefusesTheDeletion(): void
    {
        // A composite foreign key is not part of the check, so only the database refuses the deletion.
        $this->connection()->executeStatement('ALTER TABLE encounter ADD CONSTRAINT test_encounter_id_hospital UNIQUE (id, hospital_id)');
        $this->connection()->executeStatement('CREATE TABLE test_composite_record (encounter_id INT NOT NULL, hospital_id INT NOT NULL, FOREIGN KEY (encounter_id, hospital_id) REFERENCES encounter (id, hospital_id))');
        $this->connection()->executeStatement('INSERT INTO test_composite_record VALUES (?, ?)', [$this->encounters['empty'], $this->hospital->getId()]);

        $result = $this->cleanup()->run((int) $this->hospital->getId());

        self::assertEquals(new EncounterCleanupResult(hospitals: 1, skippedHospitals: 1), $result);
        self::assertCount(3, $this->remainingEncounters(), 'The hospital was rolled back as a whole.');
    }

    public function testWithoutAnyRecordTableEveryEncounterIsEmpty(): void
    {
        $this->dropTheRecordTablesForeignKeys();

        $result = $this->cleanup()->run((int) $this->hospital->getId());

        self::assertSame(3, $result->removed);
        self::assertSame([], $this->remainingEncounters());
    }

    public function testAFailureIsRethrown(): void
    {
        $cleanup = new EncounterCleanup($this->connection(), $this->failingLock());

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('lock failed');

        $cleanup->run((int) $this->hospital->getId());
    }

    public function testAFailureRollsTheHospitalBack(): void
    {
        $cleanup = new EncounterCleanup($this->connection(), $this->failingLock());
        $level = $this->connection()->getTransactionNestingLevel();

        $this->runIgnoringItsFailure($cleanup);

        self::assertSame($level, $this->connection()->getTransactionNestingLevel(), 'The hospital transaction is closed.');
        self::assertCount(3, $this->remainingEncounters());
    }

    private function failingLock(): EncounterHospitalLockInterface
    {
        return new class implements EncounterHospitalLockInterface {
            #[\Override]
            public function lock(int $hospitalId): void
            {
                throw new \RuntimeException('lock failed');
            }
        };
    }

    private function runIgnoringItsFailure(EncounterCleanup $cleanup): void
    {
        try {
            $cleanup->run((int) $this->hospital->getId());
        } catch (\RuntimeException) {
            // testAFailureIsRethrown checks the failure itself.
        }
    }

    /**
     * Drops every foreign key that refuses or blocks deleting an encounter (the record tables of the schemas).
     */
    private function dropTheRecordTablesForeignKeys(): void
    {
        $constraints = $this->connection()->fetchAllAssociative(
            "SELECT conrelid::regclass::text AS table, quote_ident(conname) AS name FROM pg_constraint WHERE contype = 'f' AND confrelid = 'encounter'::regclass AND confdeltype IN ('r', 'a')",
        );
        foreach ($constraints as $constraint) {
            $this->connection()->executeStatement(sprintf('ALTER TABLE %s DROP CONSTRAINT %s', (string) $constraint['table'], (string) $constraint['name']));
        }
    }

    private function emptyEncounter(string $case, ?int $allocationId = null): int
    {
        return (int) $this->connection()->fetchOne(
            "INSERT INTO encounter (hospital_id, key_generation, case_key, anchor_at, age, sex, created_at, allocation_id) VALUES (?, 1, ?, '2026-10-12 12:00:00', 40, 'F', '2026-10-12 12:00:00', ?) RETURNING id",
            [$this->hospital->getId(), hash('sha256', $case), $allocationId],
        );
    }

    /**
     * @return list<int>
     */
    private function remainingEncounters(): array
    {
        return array_map(intval(...), $this->connection()->fetchFirstColumn('SELECT id FROM encounter WHERE hospital_id = ? ORDER BY id', [$this->hospital->getId()]));
    }

    private function cleanup(): EncounterCleanupInterface
    {
        $cleanup = self::getContainer()->get(EncounterCleanupInterface::class);
        self::assertInstanceOf(EncounterCleanupInterface::class, $cleanup);

        return $cleanup;
    }

    private function connection(): Connection
    {
        return $this->encounterEntityManager()->getConnection();
    }
}
