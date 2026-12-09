<?php

declare(strict_types=1);

namespace App\Tests\Import\Integration\Application\Structure;

use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Application\DTO\ImportRunContext;
use App\Import\Application\Service\ImportRunLifecycle;
use App\Import\Application\Structure\ImportFileStructureGuard;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\Entity\ImportReject;
use App\Import\Domain\Entity\ImportRun;
use App\Import\Domain\Enum\ImportRunReasonCode;
use App\Import\Domain\Enum\ImportRunStatus;
use App\Import\Domain\Enum\ImportRunTrigger;
use App\Import\Domain\Enum\ImportStatus;
use App\Import\Domain\Enum\ImportType;
use App\Import\Domain\ValueObject\ImportFileFormatProfile;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Import\Infrastructure\Repository\ImportRunRepository;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Domain\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * #1005: the file layout pre-check ends a run before any row is mapped. The closure header below has the 13 required
 * columns plus "Bemerkung". #1993: the same read puts the format profile on the import.
 */
final class ImportFileStructureGuardTest extends DatabaseKernelTestCase
{
    use ClockSensitiveTrait;

    private const array CLOSURE_HEADER = [
        'Krankenhaus-Kurzname', 'Fachgebiet', 'Fachbereich', 'Behandlungsdringlichkeit', 'Grund', 'Typ',
        'Datum (Schließungs-Beginn)', 'Uhrzeit (Schließungs-Beginn)', 'Datum (Schließungs-Ende)',
        'Uhrzeit (Schließungs-Ende)', 'Schließungs-Dauer (Minuten)', 'Eingetragen am', 'Geändert am', 'Bemerkung',
    ];

    /** @var list<string> */
    private array $files = [];

    protected function setUp(): void
    {
        self::bootKernel();
        self::mockTime('2026-03-15 10:00:00');
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), $this->files);

        parent::tearDown();
    }

    public function testAFileThatPassesLeavesTheRunOpen(): void
    {
        $importId = $this->createImport();
        $run = $this->register($importId);
        $file = $this->writeFile(self::CLOSURE_HEADER, 3, 14);

        $result = $this->guard()->failUnsupported(new ImportRunContext($importId, $run->getId()), $file, ImportType::CLOSURE, $this->import($importId));

        self::assertNull($result);
        self::assertSame(ImportRunStatus::Queued, $this->reloadRun($run)->getStatus());
        self::assertSame([], $this->rejectsOf($importId));
    }

    public function testAFileThatPassesPutsItsFormatProfileOnTheLoadedImportForTheNextFlush(): void
    {
        $importId = $this->createImport();
        $run = $this->register($importId);
        $file = $this->writeFile(self::CLOSURE_HEADER, 3, 14);
        $import = $this->import($importId);

        $this->guard()->failUnsupported(new ImportRunContext($importId, $run->getId()), $file, ImportType::CLOSURE, $import);
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        $profile = $this->import($importId)->getFormatProfile();
        self::assertInstanceOf(ImportFileFormatProfile::class, $profile);
        // Header and 3 records, every field quoted, LF; 14 header columns of which only "Bemerkung" is read too.
        self::assertSame(3, $profile->records);
        self::assertSame(['crlf' => 0, 'lf' => 4, 'cr' => 0], $profile->recordEndings);
        self::assertSame([4 * 14, 0], [$profile->quotedFields, $profile->unquotedFields]);
        self::assertSame(14, $profile->headerColumns);
        self::assertSame([], $profile->unknownColumns);
        self::assertSame(ImportFileFormatProfile::CLOSURE_LAYOUT_FLAT, $profile->closureLayout());
    }

    public function testAnUnsupportedLayoutStoresTheFormatProfileWithTheFailure(): void
    {
        $importId = $this->createImport();
        $run = $this->register($importId);
        $header = array_values(array_diff(self::CLOSURE_HEADER, ['Fachbereich', 'Typ']));
        $file = $this->writeFile($header, 3, 12);

        $this->guard()->failUnsupported(new ImportRunContext($importId, $run->getId()), $file, ImportType::CLOSURE, $this->import($importId));

        $profile = $this->import($importId)->getFormatProfile();
        self::assertInstanceOf(ImportFileFormatProfile::class, $profile);
        self::assertSame([3, 12], [$profile->records, $profile->headerColumns]);
    }

    public function testAnUnsupportedLayoutFailsTheRunWithFormatUnsupported(): void
    {
        $importId = $this->createImport();
        $run = $this->register($importId);
        $header = array_values(array_diff(self::CLOSURE_HEADER, ['Fachbereich', 'Typ']));
        $file = $this->writeFile($header, 3, 12);

        $result = $this->guard()->failUnsupported(new ImportRunContext($importId, $run->getId()), $file, ImportType::CLOSURE, $this->import($importId));

        self::assertTrue($result);
        $stored = $this->reloadRun($run);
        self::assertSame(ImportRunStatus::Failed, $stored->getStatus());
        self::assertSame(ImportRunReasonCode::FormatUnsupported, $stored->getReasonCode());
        $import = $this->import($importId);
        self::assertSame(ImportStatus::FAILED, $import->getStatus());
        self::assertSame(1, $import->getRunCount());
    }

    public function testAnUnsupportedLayoutIsRecordedAsOneRejectWithTheFacts(): void
    {
        $importId = $this->createImport();
        $run = $this->register($importId);
        $header = array_values(array_diff(self::CLOSURE_HEADER, ['Fachbereich', 'Typ']));
        $file = $this->writeFile($header, 3, 12);

        $this->guard()->failUnsupported(new ImportRunContext($importId, $run->getId()), $file, ImportType::CLOSURE, $this->import($importId));

        $rejects = $this->rejectsOf($importId);
        self::assertCount(1, $rejects);
        self::assertSame(
            ['FORMAT_UNSUPPORTED | Unsupported file layout | missing columns: fachbereich, typ | records: 3 | header columns: 12 | records with another column count: 0'],
            $rejects[0]->getMessages(),
        );
        self::assertNull($rejects[0]->getLineNumber(), 'No record has another column count.');
        self::assertSame([], $rejects[0]->getRow());
    }

    public function testARunThatIsNoLongerCurrentIsNotFailed(): void
    {
        $importId = $this->createImport();
        $superseded = $this->register($importId);
        $this->register($importId);
        $header = array_values(array_diff(self::CLOSURE_HEADER, ['Fachbereich', 'Typ']));
        $file = $this->writeFile($header, 3, 12);

        $result = $this->guard()->failUnsupported(new ImportRunContext($importId, $superseded->getId()), $file, ImportType::CLOSURE, $this->import($importId));

        self::assertFalse($result);
        self::assertSame(ImportRunStatus::Superseded, $this->reloadRun($superseded)->getStatus());
        self::assertSame([], $this->rejectsOf($importId));
    }

    private function guard(): ImportFileStructureGuard
    {
        return self::getContainer()->get(ImportFileStructureGuard::class);
    }

    private function createImport(): int
    {
        $state = StateFactory::createOne();
        $import = ImportFactory::createOne([
            'hospital' => HospitalFactory::createOne(['state' => $state, 'dispatchArea' => DispatchAreaFactory::createOne(['state' => $state])]),
            'createdBy' => UserFactory::createOne(),
            'type' => ImportType::CLOSURE,
            'status' => ImportStatus::PENDING,
            'runCount' => 0,
        ]);

        return (int) $import->getId();
    }

    private function register(int $importId): ImportRun
    {
        return self::getContainer()->get(ImportRunLifecycle::class)->register($importId, ImportRunTrigger::Console);
    }

    private function reloadRun(ImportRun $run): ImportRun
    {
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $stored = self::getContainer()->get(ImportRunRepository::class)->find($run->getId());
        self::assertInstanceOf(ImportRun::class, $stored);

        return $stored;
    }

    private function import(int $importId): Import
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();
        $import = $entityManager->find(Import::class, $importId);
        self::assertInstanceOf(Import::class, $import);

        return $import;
    }

    /**
     * @return list<ImportReject>
     */
    private function rejectsOf(int $importId): array
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();

        return array_values($entityManager->getRepository(ImportReject::class)->findBy(['import' => $importId]));
    }

    /**
     * @param list<string> $header
     */
    private function writeFile(array $header, int $records, int $fieldsPerRecord): string
    {
        $quote = static fn (string $value): string => '"'.$value.'"';
        $record = implode(';', array_map($quote, array_fill(0, $fieldsPerRecord, 'value')));
        $file = tempnam(sys_get_temp_dir(), 'structure-guard-');
        self::assertIsString($file);
        file_put_contents($file, implode("\n", [implode(';', array_map($quote, $header)), ...array_fill(0, $records, $record)])."\n");
        $this->files[] = $file;

        return $file;
    }
}
