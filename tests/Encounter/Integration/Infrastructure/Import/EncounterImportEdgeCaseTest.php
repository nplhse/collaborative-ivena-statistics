<?php

declare(strict_types=1);

namespace App\Tests\Encounter\Integration\Infrastructure\Import;

use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Encounter\Application\Import\EncounterKeyGenerationChangedException;
use App\Encounter\Application\Import\ImportEncountersDispatcher;
use App\Encounter\Domain\Entity\EncounterImport;
use App\Encounter\Domain\Enum\AnchorSource;
use App\Encounter\Domain\Enum\EncounterGrantAction;
use App\Encounter\Infrastructure\Import\EncounterFileImporter;
use App\Import\Application\Exception\ImportNotFoundException;
use App\Import\Application\Exception\ImportTypeMismatchException;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\Entity\ImportRun;
use App\Import\Domain\Enum\ImportRunReasonCode;
use App\Import\Domain\Enum\ImportRunTrigger;
use App\Import\Domain\Enum\ImportStatus;
use App\Import\Domain\Enum\ImportType;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Tests\Support\Encounter\EdVisitFileBuilder;
use App\Tests\Support\Encounter\EncounterImportRunner;
use App\Tests\Support\Encounter\EncounterTestFixtures;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use Cois\Plugin\EdVisit\Domain\Entity\EncounterSuspectedDuplicate;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * Edge cases of the encounter import (#1048): failing preconditions of a run, the key generation check inside the
 * writing commit (EncounterFileImporter), the admitting department and the suspected-duplicate mapping. The
 * department lookup itself is tested in tests/Encounter/Integration/Infrastructure/Query/DepartmentCatalogQueryTest.
 */
#[ResetDatabase]
final class EncounterImportEdgeCaseTest extends KernelTestCase
{
    use EncounterImportRunner;
    use EncounterTestFixtures;
    use Factories;

    private Hospital $hospital;

    private User $uploader;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->hospital = $this->hospital($this->user());
        $this->uploader = $this->user();
        $this->encounterGrant($this->hospital, $this->uploader, [EncounterGrantAction::Upload]);
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->removeEncounterFiles();
        parent::tearDown();
    }

    public function testAdmittingDepartmentIsStoredOnTheVisit(): void
    {
        $department = DepartmentFactory::createOne(['name' => 'Innere Medizin', 'createdBy' => UserFactory::createOne()]);

        $importId = $this->uploadEncounterFile($this->hospital, $this->uploader, EdVisitFileBuilder::create()
            ->visit('a', '2026-10-01T08:15', overrides: ['admitting_department' => 'innere medizin'])
            ->build(), 'with department');

        self::assertSame($department->getId(), (int) $this->connection()->fetchOne('SELECT admitting_department_id FROM ed_visit WHERE import_id = ?', [$importId]));
    }

    public function testKeyGenerationIsCheckedAgainInTheWritingCommit(): void
    {
        $importId = $this->importWhoseVisitsAreGone('stale');
        // A key change between the check before the run and the commit (#1050).
        $this->connection()->executeStatement('UPDATE encounter_key_state SET key_generation = 2 WHERE hospital_id = ?', [$this->hospital->getId()]);

        $failure = $this->attemptToImportAgain($importId);

        self::assertInstanceOf(EncounterKeyGenerationChangedException::class, $failure);
        self::assertStringContainsString('uploaded with key generation 1; the hospital is at generation 2.', $failure->getMessage());
        self::assertSame(0, $this->encounterCount($importId), 'Nothing was written.');
    }

    public function testKeyChangeInProgressStopsTheWritingCommit(): void
    {
        $importId = $this->importWhoseVisitsAreGone('during change');
        $this->connection()->executeStatement('UPDATE encounter_key_state SET key_change_in_progress = true WHERE hospital_id = ?', [$this->hospital->getId()]);

        $this->expectException(EncounterKeyGenerationChangedException::class);
        $this->expectExceptionMessageIsOrContains('with a key change in progress');

        $this->importAgain($importId);
    }

    public function testAnUnreadableSourceFileIsAnError(): void
    {
        $importId = $this->uploadEncounterFile($this->hospital, $this->uploader, EdVisitFileBuilder::create()->visit('a', '2026-10-01T08:15')->build(), 'unreadable');
        [$import, $encounterImport] = $this->importAndEncounterImport($importId);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageIsOrContains(sprintf('Source file of encounter import #%d could not be read.', $importId));

        $this->importer()->import($import, $encounterImport, $this->projectDir().'/var/imports/test-encounter/does-not-exist.csv');
    }

    public function testMissingSourceFileFailsTheRun(): void
    {
        $importId = $this->uploadEncounterFile($this->hospital, $this->uploader, EdVisitFileBuilder::create()->visit('a', '2026-10-01T08:15')->build(), 'file gone');
        $this->removeEncounterFiles();

        $this->runEncounterImport($importId);

        self::assertSame(ImportRunReasonCode::FileNotFound, $this->lastRunReason($importId));
        self::assertSame(1, $this->encounterCount($importId), 'The data of the previous run stays when the run cannot start.');
    }

    public function testEncounterImportWithoutEncounterStateFailsAsTypeMismatch(): void
    {
        $import = ImportFactory::createOne([
            'hospital' => $this->hospital,
            'createdBy' => $this->uploader,
            'type' => ImportType::ENCOUNTER,
            'status' => ImportStatus::PENDING,
            'filePath' => 'var/imports/test-encounter/missing.csv',
        ]);

        $this->runEncounterImport((int) $import->getId());

        self::assertSame(ImportRunReasonCode::TypeMismatch, $this->lastRunReason((int) $import->getId()));
    }

    public function testAnUnexpectedErrorFailsTheRunAsProcessingError(): void
    {
        $importId = $this->uploadEncounterFile($this->hospital, $this->uploader, EdVisitFileBuilder::create()->visit('a', '2026-10-01T08:15')->build(), 'failing write');
        $this->connection()->executeStatement('DELETE FROM ed_visit WHERE import_id = ?', [$importId]);
        $this->connection()->executeStatement("CREATE FUNCTION test_fail_on_visit() RETURNS trigger LANGUAGE plpgsql AS \$\$ BEGIN RAISE EXCEPTION 'test failure'; END \$\$");
        $this->connection()->executeStatement('CREATE TRIGGER test_fail_on_visit BEFORE INSERT ON ed_visit FOR EACH ROW EXECUTE FUNCTION test_fail_on_visit()');

        $this->runEncounterImport($importId);

        self::assertSame(ImportRunReasonCode::ProcessingError, $this->lastRunReason($importId));
        self::assertSame(ImportStatus::FAILED, $this->entityManager()->find(Import::class, $importId)?->getStatus());
    }

    public function testSuspectedDuplicateIsMappedWithBothVisits(): void
    {
        $first = $this->uploadEncounterFile($this->hospital, $this->uploader, EdVisitFileBuilder::create()->visit('x at 08:00', '2026-10-01T08:00', case: 'case-x')->build(), 'first');
        $second = $this->uploadEncounterFile($this->hospital, $this->uploader, EdVisitFileBuilder::create()
            ->visit('x at 08:05', '', case: 'case-x', overrides: ['first_assessment_contact_at' => '', 'ed_admission_at' => '2026-10-01T08:05'])
            ->build(), 'second');

        $this->entityManager()->clear();
        $duplicate = $this->entityManager()->getRepository(EncounterSuspectedDuplicate::class)->findOneBy(['import' => $second]);
        self::assertInstanceOf(EncounterSuspectedDuplicate::class, $duplicate);
        self::assertSame((int) $this->connection()->fetchOne('SELECT id FROM encounter_suspected_duplicate WHERE import_id = ?', [$second]), $duplicate->getId());
        self::assertSame($second, $duplicate->getImport()->getId());
        self::assertSame($second, (int) $this->connection()->fetchOne('SELECT import_id FROM ed_visit WHERE encounter_id = ?', [$duplicate->getEncounter()->getId()]));
        self::assertSame($first, (int) $this->connection()->fetchOne('SELECT import_id FROM ed_visit WHERE encounter_id = ?', [$duplicate->getExistingEncounter()->getId()]));
        self::assertSame(3, $duplicate->getLineNumber());
        self::assertSame(5, $duplicate->getAnchorDifferenceMinutes());
        self::assertSame(AnchorSource::Admission, $duplicate->getAnchorSource());
        self::assertSame(AnchorSource::Assessment, $duplicate->getExistingAnchorSource());

        $encounterImport = $this->encounterImportOf($second);
        self::assertSame('ed_visit', $encounterImport->getSchema());
        self::assertSame(1, $encounterImport->getSchemaVersion());
        self::assertSame('1', $encounterImport->getProfileVersion());
        self::assertSame('1.0.0', $encounterImport->getToolVersion());
        self::assertNull($encounterImport->getFileRejection());
        self::assertFalse($encounterImport->isSourceFileDeleted());
    }

    /**
     * @return iterable<string, array{ImportType|null, class-string<\Throwable>}>
     */
    public static function importsTheDispatcherRefuses(): iterable
    {
        yield 'missing import' => [null, ImportNotFoundException::class];
        yield 'allocation import' => [ImportType::ALLOCATION, ImportTypeMismatchException::class];
    }

    /**
     * @param class-string<\Throwable> $refusal
     */
    #[DataProvider('importsTheDispatcherRefuses')]
    public function testTheDispatcherRefusesMissingImportsAndOtherTypes(?ImportType $type, string $refusal): void
    {
        $importId = $this->importIdOfType($type);

        $this->expectException($refusal);

        $this->dispatcher()->dispatch($importId, ImportRunTrigger::Console);
    }

    /**
     * Uploads one visit and removes it again, so a second import call of the file would write it anew.
     */
    private function importWhoseVisitsAreGone(string $name): int
    {
        $importId = $this->uploadEncounterFile($this->hospital, $this->uploader, EdVisitFileBuilder::create()->visit('a', '2026-10-01T08:15')->build(), $name);
        $this->connection()->executeStatement('DELETE FROM ed_visit WHERE import_id = ?', [$importId]);

        return $importId;
    }

    private function importAgain(int $importId): void
    {
        [$import, $encounterImport] = $this->importAndEncounterImport($importId);
        $this->importer()->import($import, $encounterImport, $this->projectDir().'/'.$import->getFilePath());
    }

    private function attemptToImportAgain(int $importId): ?\Throwable
    {
        try {
            $this->importAgain($importId);
        } catch (\Throwable $exception) {
            return $exception;
        }

        return null;
    }

    /**
     * @return array{Import, EncounterImport}
     */
    private function importAndEncounterImport(int $importId): array
    {
        $em = $this->entityManager();
        $em->clear();
        $import = $em->find(Import::class, $importId);
        self::assertInstanceOf(Import::class, $import);
        $encounterImport = $em->getRepository(EncounterImport::class)->findOneBy(['import' => $importId]);
        self::assertInstanceOf(EncounterImport::class, $encounterImport);

        return [$import, $encounterImport];
    }

    private function importer(): EncounterFileImporter
    {
        $importer = self::getContainer()->get(EncounterFileImporter::class);
        self::assertInstanceOf(EncounterFileImporter::class, $importer);

        return $importer;
    }

    /**
     * Without a type, an import id that does not exist.
     */
    private function importIdOfType(?ImportType $type): int
    {
        if (!$type instanceof ImportType) {
            return 999_999;
        }

        return (int) ImportFactory::createOne(['hospital' => $this->hospital, 'createdBy' => $this->uploader, 'type' => $type])->getId();
    }

    private function dispatcher(): ImportEncountersDispatcher
    {
        $dispatcher = self::getContainer()->get(ImportEncountersDispatcher::class);
        self::assertInstanceOf(ImportEncountersDispatcher::class, $dispatcher);

        return $dispatcher;
    }

    private function lastRunReason(int $importId): ?ImportRunReasonCode
    {
        $this->entityManager()->clear();
        $run = $this->entityManager()->getRepository(ImportRun::class)->findOneBy(['import' => $importId], ['id' => 'DESC']);
        self::assertInstanceOf(ImportRun::class, $run);

        return $run->getReasonCode();
    }
}
