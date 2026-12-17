<?php

declare(strict_types=1);

namespace App\Tests\Encounter\Integration\Infrastructure\HospitalDataRemoval;

use App\Allocation\Domain\Entity\Hospital;
use App\Encounter\Domain\Entity\EncounterImport;
use App\Encounter\Domain\Entity\EncounterKeyState;
use App\Encounter\Infrastructure\HospitalDataRemoval\EncounterHospitalDataRemovalParticipant;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\Enum\ImportType;
use App\Tests\Support\Encounter\EncounterAllocationFixtures;
use App\Tests\Support\Encounter\EncounterDataFixtures;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * The encounter part of the hospital data removal (#1539): one hospital with an IVENA import of one allocation and an
 * import of the test schema `test_visit` with one visit assigned to it; a second hospital with one visit that stays.
 * The ED visit part is tested in the ED visit plugin (EdVisitHospitalDataRemovalTest).
 */
#[ResetDatabase]
final class EncounterHospitalDataRemovalParticipantTest extends KernelTestCase
{
    use EncounterAllocationFixtures;
    use EncounterDataFixtures;
    use Factories;

    public function testTheEncounterImportsPluginDataAndEncountersOfTheHospitalGo(): void
    {
        self::bootKernel();
        $hospital = $this->encounterHospital();
        $ivena = $this->encounterImport($hospital, 'IVENA', ImportType::ALLOCATION);
        $allocation = (int) $this->allocationAt($hospital, $ivena, '10:00')->getId();
        $visits = $this->encounterImport($hospital, 'visits');
        $this->registerEncounterImport($visits);
        $this->assignAllocation($allocation, $this->insertTestVisit($hospital, $visits, 'a', 'a', '2026-10-12 10:05'));
        $other = $this->encounterHospital();
        $this->insertTestVisit($other, $this->encounterImport($other, 'visits other'), 'a', 'a', '2026-10-12 10:05');
        $participant = self::getContainer()->get(EncounterHospitalDataRemovalParticipant::class);
        $hospitalId = (int) $hospital->getId();

        $preview = $participant->countForHospital($hospitalId);
        self::assertSame(1, $preview['encounter_imports']);
        self::assertSame(1, $preview['test_visit_visits']);
        self::assertSame(1, $preview['encounters']);

        $removed = $participant->removeForHospital($hospitalId);

        self::assertSame(1, $removed['encounter_imports']);
        self::assertSame(0, $this->rows('encounter', $hospital));
        self::assertSame(0, $this->rows('test_visit', $hospital));
        self::assertSame(1, $this->rows('import', $hospital), 'the IVENA import is left for the import step');
        self::assertSame(1, $this->rows('test_visit', $other), 'the other hospital keeps its visit');
        self::assertSame(['encounter_imports' => 0], array_intersect_key($participant->removeForHospital($hospitalId), ['encounter_imports' => 1]), 'a second run finds nothing');
    }

    public function testTheAuditEntriesOfTheRemovedRowsLoseTheirChanges(): void
    {
        self::bootKernel();
        $hospital = $this->encounterHospital();
        $visits = $this->encounterImport($hospital, 'visits');
        $encounterImport = $this->registerEncounterImport($visits);
        $this->insertTestVisit($hospital, $visits, 'a', 'a', '2026-10-12 10:05');
        $this->connection()->insert('encounter_key_state', ['hospital_id' => $hospital->getId(), 'key_generation' => 2, 'created_at' => '2026-11-01 10:00:00']);
        $keyState = (string) $this->connection()->lastInsertId();
        $other = $this->encounterHospital();
        $otherImport = $this->registerEncounterImport($this->encounterImport($other, 'visits other'));
        $entries = [
            $this->auditEntry(EncounterImport::class, $encounterImport),
            $this->auditEntry(EncounterKeyState::class, $keyState),
        ];
        $otherEntry = $this->auditEntry(EncounterImport::class, $otherImport);

        self::getContainer()->get(EncounterHospitalDataRemovalParticipant::class)->removeForHospital((int) $hospital->getId());

        foreach ($entries as $entry) {
            self::assertSame(['action' => 'update', 'changes' => '[]'], $this->connection()->fetchAssociative('SELECT action, changes::text FROM audit_log WHERE id = :id', ['id' => $entry]));
        }
        self::assertSame('{"keyGeneration":{"old":1,"new":2}}', $this->connection()->fetchOne('SELECT changes::text FROM audit_log WHERE id = :id', ['id' => $otherEntry]), 'the other hospital\'s entry keeps its changes');
    }

    /** An entry as an administrator's edit leaves it, with a value in `changes`; returns its id. */
    private function auditEntry(string $entityClass, string $entityId): int
    {
        $this->connection()->insert('audit_log', [
            'occurred_at' => '2026-11-05 10:00:00',
            'request_id' => 'req-1',
            'origin' => 'http',
            'action' => 'update',
            'entity_class' => $entityClass,
            'entity_id' => $entityId,
            'changes' => '{"keyGeneration":{"old":1,"new":2}}',
        ]);

        return (int) $this->connection()->lastInsertId();
    }

    /** @return string the id of the encounter import */
    private function registerEncounterImport(Import $import): string
    {
        $this->connection()->insert('encounter_import', [
            'import_id' => $import->getId(),
            'exchange_schema' => 'test_visit',
            'key_generation' => 1,
            'confirmed_at' => '2026-11-01 10:00:00',
        ]);

        return (string) $this->connection()->lastInsertId();
    }

    private function rows(string $table, Hospital $hospital): int
    {
        return (int) $this->connection()->fetchOne(\sprintf('SELECT COUNT(*) FROM %s WHERE hospital_id = :id', $table), ['id' => $hospital->getId()]);
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
