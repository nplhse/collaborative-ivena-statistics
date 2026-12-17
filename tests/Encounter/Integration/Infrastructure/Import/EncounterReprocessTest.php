<?php

declare(strict_types=1);

namespace App\Tests\Encounter\Integration\Infrastructure\Import;

use App\Allocation\Domain\Entity\Hospital;
use App\Encounter\Application\Assignment\AssignmentDecisionOutcome;
use App\Encounter\Application\Assignment\AssignmentState;
use App\Encounter\Application\Contract\AssignmentDeciderInterface;
use App\Encounter\Contract\Assignment\AssignmentKind;
use App\Encounter\Domain\Enum\EncounterGrantAction;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\Enum\ImportStatus;
use App\Import\Domain\Enum\ImportType;
use App\Tests\Fixtures\Plugin\InpatientStay\InpatientStayDimension;
use App\Tests\Support\Encounter\EncounterAllocationFixtures;
use App\Tests\Support\Encounter\EncounterDataFixtures;
use App\Tests\Support\Encounter\EncounterImportRunner;
use App\Tests\Support\Encounter\EncounterTestFixtures;
use App\Tests\Support\Encounter\Poc\InpatientStayPoc;
use App\Tests\Support\Encounter\TestVisitFileBuilder;
use App\User\Domain\Entity\User;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Filesystem\Filesystem;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * Reprocessing an encounter import (#1300, ADR 029) with files of the test schema `test_visit` (#2714): the run writes
 * in one transaction, so a failed or rejected reprocess keeps the last successful run, and reprocessing a stay import
 * removes its decisions. Visit "a" at 08:15 is assigned to allocation X (08:30); "b" and "c" are unassigned. How ED
 * visits reconcile by fingerprint is tested in the ED visit plugin (EdVisitReprocessTest).
 */
#[ResetDatabase]
final class EncounterReprocessTest extends KernelTestCase
{
    use EncounterAllocationFixtures;
    use EncounterDataFixtures;
    use EncounterImportRunner;
    use EncounterTestFixtures;
    use Factories;

    private Hospital $hospital;

    private User $uploader;

    private int $allocationX;

    private int $visitImportId;

    /** @var array<string, int> */
    private array $visits;

    private int $moreVisitsImportId = 0;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->hospital = $this->hospital($this->user());
        $this->uploader = $this->user();
        $this->encounterGrant($this->hospital, $this->uploader, [EncounterGrantAction::Upload, EncounterGrantAction::Review]);
        $this->allocationX = (int) $this->allocationAt($this->hospital, $this->encounterImport($this->hospital, 'allocations', ImportType::ALLOCATION), '08:30')->getId();
        $this->visitImportId = $this->uploadEncounterFile($this->hospital, $this->uploader, $this->file('a', 'b', 'c')->build(), 'visits');
        $this->visits = $this->visitIdsOfImport($this->visitImportId, 'a', 'b', 'c');
        $this->assignAllocation($this->allocationX, $this->visits['a']);
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->removeEncounterFiles();
        parent::tearDown();
    }

    public function testAKeptVisitWithAnAttachedStayKeepsEncounterStayAndAssignment(): void
    {
        $stayImportId = $this->uploadEncounterFile($this->hospital, $this->uploader, InpatientStayPoc::stays(), 'stays', schema: InpatientStayDimension::SCHEMA);
        $stayOfA = (int) $this->connection()->fetchOne('SELECT id FROM test_inpatient_stay WHERE import_id = ? AND encounter_id = ?', [$stayImportId, $this->visits['a']]);
        self::assertGreaterThan(0, $stayOfA);

        $this->runEncounterImport($this->visitImportId);

        self::assertSame($this->visits, $this->visitIdsOfImport($this->visitImportId, 'a', 'b', 'c'));
        self::assertSame($this->visits['a'], (int) $this->connection()->fetchOne('SELECT encounter_id FROM test_inpatient_stay WHERE id = ?', [$stayOfA]));
        self::assertSame($this->visits['a'], $this->encounterOfX());
    }

    public function testAFailedReprocessKeepsTheLastSuccessfulRun(): void
    {
        $before = $this->snapshot($this->visitImportId);
        $this->replaceSourceFile($this->visitImportId, $this->file('a', 'c', 'd')->visit('e', '2026-10-12T20:00', overrides: ['age' => '377'])->build());
        // Fails late: after the handler removed b and refreshed a and c, while d is inserted.
        $this->connection()->executeStatement(sprintf(
            "CREATE FUNCTION test_fail_on_d() RETURNS trigger LANGUAGE plpgsql AS \$\$ BEGIN IF NEW.visit_fingerprint = '%s' THEN RAISE EXCEPTION 'test failure'; END IF; RETURN NEW; END \$\$",
            TestVisitFileBuilder::fingerprint('d'),
        ));
        $this->connection()->executeStatement('CREATE TRIGGER test_fail_on_d BEFORE INSERT ON test_visit FOR EACH ROW EXECUTE FUNCTION test_fail_on_d()');

        $this->runEncounterImport($this->visitImportId);

        self::assertSame(ImportStatus::FAILED, $this->freshImport($this->visitImportId)->getStatus(), 'The new run is shown as failed.');
        self::assertSame($before, $this->snapshot($this->visitImportId), 'Visits, assignment, rejects and counters are those of the last successful run.');
    }

    public function testAReprocessAboveTheRejectionLimitKeepsTheLastSuccessfulRun(): void
    {
        $before = $this->snapshot($this->visitImportId);
        // 1 valid + 2 rejected rows: 2 / 3 = 66.7 % rejected. Without the guard, b and c would be removed.
        $this->replaceSourceFile($this->visitImportId, $this->file('a')
            ->visit('e', '2026-10-12T20:00', overrides: ['age' => '377'])
            ->visit('f', '2026-10-12T21:00', overrides: ['age' => '377'])
            ->build());

        $this->runEncounterImport($this->visitImportId);

        self::assertSame(ImportStatus::FAILED, $this->freshImport($this->visitImportId)->getStatus());
        self::assertSame($before, $this->snapshot($this->visitImportId));
    }

    public function testAFirstImportAboveTheRejectionLimitWritesNoRecordsAndKeepsItsRejects(): void
    {
        // 1 valid + 2 rejected rows: 2 / 3 = 66.7 % rejected.
        $id = $this->uploadEncounterFile($this->hospital, $this->uploader, TestVisitFileBuilder::create()
            ->visit('x', '2026-10-13T08:00', 'X')
            ->visit('y', '2026-10-13T09:00', 'Y', overrides: ['age' => '377'])
            ->visit('z', '2026-10-13T10:00', 'Z', overrides: ['age' => '377'])
            ->build(), 'failing file');

        self::assertSame(ImportStatus::FAILED, $this->freshImport($id)->getStatus());
        self::assertSame(0, $this->encounterCount($id));
        self::assertSame(2, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM import_reject WHERE import_id = ?', [$id]));
        self::assertSame(2, $this->encounterImportOf($id)->getRejected());
    }

    public function testAFailedReprocessOfAStayImportKeepsItsPendingRecordsAndDecisions(): void
    {
        $stayImportId = $this->stayImportWithAConflict();
        $conflict = (int) $this->connection()->fetchOne("SELECT id FROM encounter_pending_assignment WHERE import_id = ? AND kind = 'ambiguous'", [$stayImportId]);
        $this->connection()->executeStatement(
            "UPDATE encounter_pending_assignment SET status = 'deferred', seen_kind = kind, seen_candidates = candidates, decided_at = '2026-11-16 10:00:00', decided_by_id = ? WHERE id = ?",
            [$this->uploader->getId(), $conflict],
        );
        $this->connection()->executeStatement(
            "INSERT INTO encounter_assignment_decision (hospital_id, import_id, exchange_schema, record_id, action, seen_kind, seen_candidates, encounter_id, decided_by_id, decided_at)
             SELECT hospital_id, import_id, exchange_schema, record_id, 'deferred', kind, candidates, NULL, ?, '2026-11-16 10:00:00' FROM encounter_pending_assignment WHERE id = ?",
            [$this->uploader->getId(), $conflict],
        );
        $pending = $this->connection()->fetchAllAssociative('SELECT exchange_schema, record_id, status, kind, candidates FROM encounter_pending_assignment WHERE import_id = ? ORDER BY record_id', [$stayImportId]);
        $stays = $this->connection()->fetchAllAssociative('SELECT id, encounter_id FROM test_inpatient_stay WHERE import_id = ? ORDER BY id', [$stayImportId]);
        $this->connection()->executeStatement("CREATE FUNCTION test_fail_on_stay() RETURNS trigger LANGUAGE plpgsql AS \$\$ BEGIN RAISE EXCEPTION 'test failure'; END \$\$");
        $this->connection()->executeStatement('CREATE TRIGGER test_fail_on_stay BEFORE INSERT ON test_inpatient_stay FOR EACH ROW EXECUTE FUNCTION test_fail_on_stay()');

        $this->runEncounterImport($stayImportId);

        self::assertSame(ImportStatus::FAILED, $this->freshImport($stayImportId)->getStatus());
        self::assertSame($pending, $this->connection()->fetchAllAssociative('SELECT exchange_schema, record_id, status, kind, candidates FROM encounter_pending_assignment WHERE import_id = ? ORDER BY record_id', [$stayImportId]));
        self::assertSame(1, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM encounter_assignment_decision WHERE import_id = ?', [$stayImportId]));
        self::assertSame($stays, $this->connection()->fetchAllAssociative('SELECT id, encounter_id FROM test_inpatient_stay WHERE import_id = ? ORDER BY id', [$stayImportId]));
    }

    public function testAReprocessOfAStayImportRemovesItsDecisionsAndOpensTheConflictAgain(): void
    {
        $stayImportId = $this->stayImportWithAConflict();
        $conflict = (int) $this->connection()->fetchOne("SELECT id FROM encounter_pending_assignment WHERE import_id = ? AND kind = 'ambiguous'", [$stayImportId]);
        $decider = self::getContainer()->get(AssignmentDeciderInterface::class);
        self::assertInstanceOf(AssignmentDeciderInterface::class, $decider);
        $seen = new AssignmentState(AssignmentKind::Ambiguous, array_values($this->visitIdsOfImport($this->moreVisitsImportId, 'B2', 'C2')));
        self::assertSame(AssignmentDecisionOutcome::Decided, $decider->defer((int) $this->hospital->getId(), $conflict, $seen, $this->uploader));

        $this->runEncounterImport($stayImportId);

        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM encounter_assignment_decision WHERE import_id = ?', [$stayImportId]));
        self::assertSame(['open'], $this->connection()->fetchFirstColumn("SELECT status FROM encounter_pending_assignment WHERE import_id = ? AND kind = 'ambiguous'", [$stayImportId]));
    }

    /**
     * Visits B2 and C2 share the case of stay row 3 (InpatientStayPoc), which becomes an ambiguous conflict.
     */
    private function stayImportWithAConflict(): int
    {
        $this->moreVisitsImportId = $this->uploadEncounterFile($this->hospital, $this->uploader, TestVisitFileBuilder::create()
            ->visit('B2', '2026-10-12T10:15', 'BC')
            ->visit('C2', '2026-10-12T16:40', 'BC')
            ->build(), 'more visits');

        return $this->uploadEncounterFile($this->hospital, $this->uploader, InpatientStayPoc::stays(), 'stays', schema: InpatientStayDimension::SCHEMA);
    }

    private function file(string ...$labels): TestVisitFileBuilder
    {
        $times = ['a' => '2026-10-12T08:15', 'b' => '2026-10-12T09:15', 'c' => '2026-10-12T15:40', 'd' => '2026-10-12T18:05'];
        $file = TestVisitFileBuilder::create();
        foreach ($labels as $label) {
            // Upper-case case labels, as in InpatientStayPoc: the stay of row 1 has the case of visit A.
            $file = $file->visit($label, $times[$label], strtoupper($label));
        }

        return $file;
    }

    private function replaceSourceFile(int $importId, string $content): void
    {
        new Filesystem()->dumpFile($this->projectDir().'/'.$this->freshImport($importId)->getFilePath(), $content);
    }

    private function freshImport(int $importId): Import
    {
        $this->entityManager()->clear();
        $import = $this->entityManager()->find(Import::class, $importId);
        self::assertInstanceOf(Import::class, $import);

        return $import;
    }

    private function encounterOfX(): ?int
    {
        $id = $this->connection()->fetchOne('SELECT id FROM encounter WHERE allocation_id = ?', [$this->allocationX]);

        return false === $id ? null : (int) $id;
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(int $importId): array
    {
        $connection = $this->connection();
        $encounterImport = $this->encounterImportOf($importId);

        return [
            'visits' => $connection->fetchAllAssociative('SELECT encounter_id, visit_fingerprint, arrived_at FROM test_visit WHERE import_id = ? ORDER BY encounter_id', [$importId]),
            'assignments' => $connection->fetchAllAssociative('SELECT id, allocation_id FROM encounter WHERE allocation_id IS NOT NULL ORDER BY id'),
            'rejects' => (int) $connection->fetchOne('SELECT COUNT(*) FROM import_reject WHERE import_id = ?', [$importId]),
            // The report of the encounter import; the import row describes the failed run itself (status, row counts).
            'counters' => [$encounterImport->getInserted(), $encounterImport->getDuplicates(), $encounterImport->getRejected()],
        ];
    }
}
