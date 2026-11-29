<?php

declare(strict_types=1);

namespace App\Tests\Encounter\Integration\Infrastructure\Import;

use App\Allocation\Domain\Entity\Hospital;
use App\Encounter\Application\Assignment\AssignmentDecisionOutcome;
use App\Encounter\Application\Assignment\AssignmentState;
use App\Encounter\Application\Contract\AssignmentDeciderInterface;
use App\Encounter\Contract\Assignment\AssignmentKind;
use App\Encounter\Contract\Assignment\AssignmentRequest;
use App\Encounter\Contract\Assignment\EncounterAssignmentsInterface;
use App\Encounter\Contract\Import\SchemaWriteContext;
use App\Encounter\Domain\Enum\Sex;
use App\Import\Application\Service\ImportDeletionService;
use App\Import\Domain\Entity\Import;
use App\Tests\Fixtures\Plugin\InpatientStay\InpatientStayDimension;
use App\Tests\Support\Encounter\EncounterDataFixtures;
use App\Tests\Support\Encounter\EncounterFileBuilder;
use App\Tests\Support\Encounter\EncounterTestFixtures;
use App\User\Domain\Entity\User;
use Cois\Plugin\EdVisit\Domain\Entity\EdVisit;
use Cois\Plugin\EdVisit\Domain\Entity\EncounterTimes;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * EncounterImportDataRemover through the deletion of an import (#1307): the pending records of the import's
 * records and the manual decisions on them go with it. Visits B and C share one case; each of the two stay
 * imports has one stay with that case, an ambiguous conflict that reviewer R left unassigned.
 */
#[ResetDatabase]
final class EncounterImportDataRemoverTest extends KernelTestCase
{
    use EncounterDataFixtures;
    use EncounterTestFixtures;
    use Factories;

    private Hospital $hospital;

    private User $reviewer;

    private Import $visitImport;

    /** @var list<int> */
    private array $candidates = [];

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->hospital = $this->encounterHospital();
        $this->reviewer = $this->user();
        $this->visitImport = $this->encounterImport($this->hospital, 'ed visits');
        $this->candidates = [$this->encounter('B'), $this->encounter('C')];
    }

    public function testDeletingAStayImportRemovesItsPendingRecordsAndTheDecisionsOnThem(): void
    {
        $deleted = $this->deferredStayImport('stays 1');
        $kept = $this->deferredStayImport('stays 2');

        $this->deletionService()->delete($deleted);

        self::assertSame([(int) $kept->getId()], $this->importIdsOf('encounter_assignment_decision'));
        self::assertSame([(int) $kept->getId()], $this->importIdsOf('encounter_pending_assignment'));
    }

    private function encounter(string $label): int
    {
        $id = $this->encounterRepository()->insertIfNewReturningId(new EdVisit(
            hospital: $this->hospital,
            import: $this->visitImport,
            keyGeneration: 1,
            visitFingerprint: hash('sha256', 'visit|'.$label),
            caseKey: EncounterFileBuilder::caseKey('BC'),
            age: 54,
            sex: Sex::Female,
            times: new EncounterTimes(firstAssessmentContactAt: new \DateTimeImmutable('2026-10-12 08:15')),
        ));
        self::assertIsInt($id);

        return $id;
    }

    /** A stay import with one stay of case BC, its pending record and R's decision to leave it unassigned. */
    private function deferredStayImport(string $name): Import
    {
        $hospitalId = (int) $this->hospital->getId();
        $import = $this->encounterImport($this->hospital, $name);
        $stayId = (int) $this->connection()->fetchOne(
            'INSERT INTO test_inpatient_stay (hospital_id, key_generation, import_id, encounter_id, stay_fingerprint, case_key, admitted_at, discharge_diagnosis, discharged_at)
             VALUES (?, 1, ?, NULL, ?, ?, ?, ?, NULL) RETURNING id',
            [$hospitalId, $import->getId(), hash('sha256', 'stay|'.$name), EncounterFileBuilder::caseKey('BC'), '2026-10-12 17:20:00', 'J18.9'],
        );
        $request = new AssignmentRequest($hospitalId, 1, null, EncounterFileBuilder::caseKey('BC'), new \DateTimeImmutable('2026-10-12 17:20'));
        $assignments = self::getContainer()->get(EncounterAssignmentsInterface::class);
        self::assertInstanceOf(EncounterAssignmentsInterface::class, $assignments);
        $assignments->recordPending(new SchemaWriteContext($hospitalId, (int) $import->getId(), 1), InpatientStayDimension::SCHEMA, (string) $stayId, $request, $assignments->find($request));
        $this->encounterEntityManager()->flush();

        $pendingId = (int) $this->connection()->fetchOne('SELECT id FROM encounter_pending_assignment WHERE record_id = ?', [(string) $stayId]);
        $decider = self::getContainer()->get(AssignmentDeciderInterface::class);
        self::assertInstanceOf(AssignmentDeciderInterface::class, $decider);
        self::assertSame(AssignmentDecisionOutcome::Decided, $decider->defer($hospitalId, $pendingId, new AssignmentState(AssignmentKind::Ambiguous, $this->candidates), $this->reviewer));

        return $import;
    }

    /**
     * @return list<int>
     */
    private function importIdsOf(string $table): array
    {
        return array_map(intval(...), $this->connection()->fetchFirstColumn(sprintf('SELECT import_id FROM %s ORDER BY id', $table)));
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
