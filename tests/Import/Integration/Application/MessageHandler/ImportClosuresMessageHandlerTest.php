<?php

declare(strict_types=1);

namespace App\Tests\Import\Integration\Application\MessageHandler;

use App\Allocation\Domain\Entity\ClosureInterval;
use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\SpecialityFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Application\Contracts\RejectWriterInterface;
use App\Import\Application\Contracts\RowReaderInterface;
use App\Import\Application\DTO\ImportRunContext;
use App\Import\Application\Event\ImportCompleted;
use App\Import\Application\Event\ImportFailed;
use App\Import\Application\Mapping\ClosureHospitalGuard;
use App\Import\Application\Message\ImportClosuresMessage;
use App\Import\Application\MessageHandler\ImportClosuresMessageHandler;
use App\Import\Application\Service\ImportRunLifecycle;
use App\Import\Application\ShortName\ShortNameRowCheck;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\Entity\ImportRun;
use App\Import\Domain\Enum\ImportRunReasonCode;
use App\Import\Domain\Enum\ImportRunStatus;
use App\Import\Domain\Enum\ImportRunTrigger;
use App\Import\Domain\Enum\ImportStatus;
use App\Import\Domain\Enum\ImportType;
use App\Import\Domain\ValueObject\ImportFileFormatProfile;
use App\Import\Infrastructure\Repository\ImportRepository;
use App\Import\Infrastructure\Repository\ImportRunRepository;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\Tests\Support\Import\TestImportStorage;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\AbstractException;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DoesNotPerformAssertions;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\Uid\Uuid;

/**
 * The runnable fixture is one valid closure row (Kardiologie, 01.01.2026 00:10–01:10) for "Closure Handler Hospital".
 * Messages without a run id take the legacy path; messages with a run id go through the import run lifecycle.
 */
final class ImportClosuresMessageHandlerTest extends DatabaseKernelTestCase
{
    use ClockSensitiveTrait;

    private const string HEADER = "Krankenhaus-Kurzname;Fachgebiet;Fachbereich;Behandlungsdringlichkeit;Datum (Schließungs-Beginn);Uhrzeit (Schließungs-Beginn);Schließungs-Dauer (Minuten);Datum (Schließungs-Ende);Uhrzeit (Schließungs-Ende);Grund;Eingetragen am;Geändert am;Typ\n";
    private const string VALID_ROW = "Closure Handler Hospital;Innere Medizin;Kardiologie;Notfallversorgung;01.01.2026;00:10:00;60;01.01.2026;01:10:00;Überlastung der Notaufnahme;01.01.2026 00:20:22;01.01.2026 00:20:22;Klinik\n";
    private const string UNKNOWN_DEPARTMENT_ROW = "Closure Handler Hospital;Innere Medizin;Unbekannt;Notfallversorgung;02.01.2026;08:00:00;30;02.01.2026;08:30:00;Überlastung der Notaufnahme;02.01.2026 08:05:00;02.01.2026 08:05:00;Klinik\n";

    private EntityManagerInterface $em;
    private ImportRepository $imports;
    private ImportRunLifecycle $lifecycle;
    private ImportClosuresMessageHandler $handler;

    /** @var list<int> */
    private array $completed = [];

    /** @var list<int> */
    private array $failed = [];

    protected function setUp(): void
    {
        self::mockTime('2026-03-15 10:00:00');
        self::bootKernel();
        $container = self::getContainer();
        $this->em = $container->get(EntityManagerInterface::class);
        $this->imports = $container->get(ImportRepository::class);
        $this->lifecycle = $container->get(ImportRunLifecycle::class);
        $this->handler = $container->get(ImportClosuresMessageHandler::class);
    }

    // Messages without a run id (legacy path)

    #[DoesNotPerformAssertions]
    public function testLegacyMessageForAnUnknownImportDoesNothing(): void
    {
        $this->handler->__invoke(new ImportClosuresMessage(2_147_483_647));
    }

    public function testLegacyMessageStoresTheIntervalsAndCompletesTheImport(): void
    {
        ['id' => $id] = $this->arrangeRunnableImport();
        $this->listenForOutcomes();

        $this->handler->__invoke(new ImportClosuresMessage($id));

        self::assertSame([$id], $this->completed);
        self::assertSame([], $this->failed);
        $import = $this->imports->find($id);
        self::assertInstanceOf(Import::class, $import);
        self::assertSame(ImportStatus::COMPLETED, $import->getStatus());
        self::assertSame(1, $import->getRowCount());
        self::assertSame(1, $import->getRowsPassed());
        self::assertSame(1, $this->intervalCount($id));
        $coverage = $import->getDataCoverage();
        self::assertNotNull($coverage, 'Coverage is stored when the run finishes.');
        self::assertSame(1, $coverage->records);
        self::assertFalse($coverage->isEmpty());
    }

    public function testLegacyMessageStoresTheFormatProfile(): void
    {
        ['id' => $id] = $this->arrangeRunnableImport();

        $this->handler->__invoke(new ImportClosuresMessage($id));

        // #2337: a legacy message reads the file through the same structure check as a run.
        $profile = $this->imports->find($id)?->getFormatProfile();
        self::assertSame([1, ImportFileFormatProfile::CLOSURE_LAYOUT_FLAT], [$profile?->records, $profile?->closureLayout()]);
    }

    public function testLegacyMessageWithAnUnsupportedLayoutFailsAndKeepsTheEarlierIntervals(): void
    {
        ['id' => $id, 'path' => $path] = $this->arrangeRunnableImport();
        // The first message stores one interval.
        $this->handler->__invoke(new ImportClosuresMessage($id));
        // #2337: a file of another layout (two columns only) is stopped before the earlier intervals are removed.
        \file_put_contents($path, "\"Spalte A\";\"Spalte B\"\n\"1\";\"2\"\n");
        $this->listenForOutcomes();

        $this->handler->__invoke(new ImportClosuresMessage($id));

        self::assertSame([$id], $this->failed);
        self::assertSame([], $this->completed);
        $this->em->clear();
        $import = $this->imports->find($id);
        self::assertInstanceOf(Import::class, $import);
        self::assertSame(ImportStatus::FAILED, $import->getStatus());
        self::assertSame(1, $this->intervalCount($id), 'The earlier intervals stay.');
        self::assertSame(2, $import->getFormatProfile()?->headerColumns);
        $messages = $this->em->getConnection()->fetchFirstColumn('SELECT messages FROM import_reject WHERE import_id = :id', ['id' => $id]);
        self::assertCount(1, $messages);
        self::assertStringContainsString('FORMAT_UNSUPPORTED', (string) $messages[0]);
    }

    public function testSecondLegacyMessageReplacesTheIntervalsOfTheFirst(): void
    {
        ['id' => $id] = $this->arrangeRunnableImport();
        // The first message stores one interval.
        $this->handler->__invoke(new ImportClosuresMessage($id));
        $this->listenForOutcomes();

        $this->handler->__invoke(new ImportClosuresMessage($id));

        self::assertSame([$id], $this->completed);
        self::assertSame([], $this->failed);
        self::assertSame(1, $this->intervalCount($id));
    }

    public function testLegacyMessageWithMissingCsvMarksTheImportFailed(): void
    {
        $owner = $this->participant();
        $id = $this->persistImport($owner, $this->hospitalOwnedBy($owner), ImportType::CLOSURE, $this->missingFile());
        $this->listenForOutcomes();

        $this->handler->__invoke(new ImportClosuresMessage($id));

        self::assertSame([$id], $this->failed);
        self::assertSame([], $this->completed);
        self::assertSame(ImportStatus::FAILED, $this->imports->find($id)?->getStatus());
    }

    public function testLegacyMessageWithEmptyCsvMarksTheImportFailed(): void
    {
        $owner = $this->participant();
        $id = $this->persistImport($owner, $this->hospitalOwnedBy($owner), ImportType::CLOSURE, $this->writeImportFile(''));
        $this->listenForOutcomes();

        $this->handler->__invoke(new ImportClosuresMessage($id));

        self::assertSame([$id], $this->failed);
        self::assertSame([], $this->completed);
        self::assertSame(ImportStatus::FAILED, $this->imports->find($id)?->getStatus());
    }

    public function testLegacyMessageWithAPathOutsideTheImportDirectoryMarksTheImportFailed(): void
    {
        $owner = $this->participant();
        $id = $this->persistImport($owner, $this->hospitalOwnedBy($owner), ImportType::CLOSURE, '/etc/passwd');
        $this->listenForOutcomes();

        $this->handler->__invoke(new ImportClosuresMessage($id));

        self::assertSame([$id], $this->failed);
        self::assertSame(ImportStatus::FAILED, $this->imports->find($id)?->getStatus());
    }

    // Messages with a run id

    public function testRunMessageCompletesItsRun(): void
    {
        ['id' => $id] = $this->arrangeRunnableImport();
        $run = $this->lifecycle->register($id, ImportRunTrigger::Console);
        $this->listenForOutcomes();

        $this->handler->__invoke($this->messageFor($id, $run));

        self::assertSame([$id], $this->completed);
        self::assertSame([], $this->failed);
        $storedRun = $this->storedRun($run);
        self::assertSame(ImportRunStatus::Completed, $storedRun->getStatus());
        self::assertSame(1, $storedRun->getRowsTotal());
        self::assertSame(1, $this->imports->find($id)?->getRunCount());
        // #1993: the run stored the format profile of the file it read.
        $profile = $this->imports->find($id)?->getFormatProfile();
        self::assertSame([1, ImportFileFormatProfile::CLOSURE_LAYOUT_FLAT], [$profile?->records, $profile?->closureLayout()]);
    }

    /**
     * #2338: a closure list that ends its lines with CR only imports like any other file.
     */
    public function testAFileWithCrLineEndingsImportsItsRows(): void
    {
        $secondRow = str_replace(['01.01.2026', '00:10:00', '01:10:00', '00:20:22'], ['03.01.2026', '10:00:00', '11:00:00', '10:05:00'], self::VALID_ROW);
        ['id' => $id, 'path' => $path] = $this->arrangeRunnableImport(self::VALID_ROW.$secondRow);
        \file_put_contents($path, \str_replace("\n", "\r", (string) \file_get_contents($path)));
        $run = $this->lifecycle->register($id, ImportRunTrigger::Console);

        $this->handler->__invoke($this->messageFor($id, $run));

        self::assertSame(ImportRunStatus::Completed, $this->storedRun($run)->getStatus());
        self::assertSame(2, $this->storedRun($run)->getRowsTotal());
        self::assertSame(2, $this->intervalCount($id));
        self::assertSame(ImportFileFormatProfile::LINE_ENDING_CR, $this->imports->find($id)?->getFormatProfile()?->lineEnding());
    }

    public function testRedeliveredMessageOfAFinishedRunIsAcknowledgedWithoutProcessing(): void
    {
        ['id' => $id] = $this->arrangeRunnableImport();
        $run = $this->lifecycle->register($id, ImportRunTrigger::Console);
        $message = $this->messageFor($id, $run);
        // The first delivery completes the run.
        $this->handler->__invoke($message);
        $this->listenForOutcomes();

        $this->handler->__invoke($message);

        self::assertSame([], $this->completed);
        self::assertSame([], $this->failed);
        self::assertSame(ImportRunStatus::Completed, $this->storedRun($run)->getStatus());
        self::assertSame(1, $this->imports->find($id)?->getRunCount());
    }

    public function testMessageOfASupersededRunIsAcknowledgedWithoutProcessing(): void
    {
        ['id' => $id] = $this->arrangeRunnableImport();
        $old = $this->lifecycle->register($id, ImportRunTrigger::Console);
        $this->lifecycle->register($id, ImportRunTrigger::Console);
        $this->listenForOutcomes();

        $this->handler->__invoke($this->messageFor($id, $old));

        self::assertSame([], $this->completed);
        self::assertSame([], $this->failed);
        self::assertSame(ImportStatus::PENDING, $this->imports->find($id)?->getStatus());
        self::assertSame(0, $this->intervalCount($id));
    }

    public function testACompletedRunIsRecordedInJobRunWithTheCountersOfTheImport(): void
    {
        ['id' => $id] = $this->arrangeRunnableImport();
        $run = $this->lifecycle->register($id, ImportRunTrigger::Console);

        $this->handler->__invoke($this->messageFor($id, $run));

        $jobRun = self::getContainer()->get(Connection::class)
            ->fetchAssociative("SELECT * FROM job_run WHERE job = 'closure_import' AND import_id = ?", [$id]);
        self::assertIsArray($jobRun);
        self::assertSame('closure_import', $jobRun['job']);
        self::assertSame('completed', $jobRun['status']);
        self::assertSame($run->getId()->toRfc4122(), $jobRun['import_run_id']);
        $metrics = json_decode((string) $jobRun['metrics'], true);
        self::assertIsArray($metrics);
        self::assertSame(1, $metrics['rows_total']);
        self::assertSame(1, $metrics['rows_ok']);
        self::assertSame(0, $metrics['rows_rejected']);
        self::assertArrayNotHasKey('rows_deduplicated', $metrics, 'Closure imports have no deduplication.');
        self::assertGreaterThanOrEqual(1, $metrics['chunks']);
    }

    public function testRunWithMissingCsvEndsAsFailedWithReasonCode(): void
    {
        $owner = $this->participant();
        $id = $this->persistImport($owner, $this->hospitalOwnedBy($owner), ImportType::CLOSURE, $this->missingFile());
        $run = $this->lifecycle->register($id, ImportRunTrigger::Console);

        $this->handler->__invoke($this->messageFor($id, $run));

        $storedRun = $this->storedRun($run);
        self::assertSame(ImportRunStatus::Failed, $storedRun->getStatus());
        self::assertSame(ImportRunReasonCode::FileNotFound, $storedRun->getReasonCode());
        self::assertSame(ImportStatus::FAILED, $this->imports->find($id)?->getStatus());
    }

    public function testRunOfAnAllocationImportEndsAsFailedWithTypeMismatch(): void
    {
        $owner = $this->participant();
        $id = $this->persistImport($owner, $this->hospitalOwnedBy($owner), ImportType::ALLOCATION, $this->missingFile());
        $run = $this->lifecycle->register($id, ImportRunTrigger::Console);

        $this->handler->__invoke($this->messageFor($id, $run));

        $storedRun = $this->storedRun($run);
        self::assertSame(ImportRunStatus::Failed, $storedRun->getStatus());
        self::assertSame(ImportRunReasonCode::TypeMismatch, $storedRun->getReasonCode());
        self::assertSame(ImportStatus::FAILED, $this->imports->find($id)?->getStatus());
    }

    public function testReprocessByAUserWithoutImportPermissionEndsAsFailedWithMissingImportPermission(): void
    {
        $owner = $this->participant();
        $stranger = $this->participant();
        $id = $this->persistImport($owner, $this->hospitalOwnedBy($owner), ImportType::CLOSURE, $this->missingFile());
        $run = $this->lifecycle->register($id, ImportRunTrigger::Reprocess, (int) $stranger->getId());

        $this->handler->__invoke($this->messageFor($id, $run));

        $storedRun = $this->storedRun($run);
        self::assertSame(ImportRunStatus::Failed, $storedRun->getStatus());
        self::assertSame(ImportRunReasonCode::MissingImportPermission, $storedRun->getReasonCode());
        self::assertSame(ImportStatus::FAILED, $this->imports->find($id)?->getStatus());
    }

    public function testReprocessByTheOwnerChecksTheOwnerInsteadOfTheCreator(): void
    {
        // #2545: the creator lost the import permission; the owner who starts the run has it, so the run gets past the
        // permission check and ends at the missing file instead.
        $owner = $this->participant();
        $stranger = $this->participant();
        $id = $this->persistImport($stranger, $this->hospitalOwnedBy($owner), ImportType::CLOSURE, $this->missingFile());
        $run = $this->lifecycle->register($id, ImportRunTrigger::Reprocess, (int) $owner->getId());

        $this->handler->__invoke($this->messageFor($id, $run));

        self::assertSame(ImportRunReasonCode::FileNotFound, $this->storedRun($run)->getReasonCode());
    }

    public function testSecondRunReplacesTheIntervalsOfTheFirst(): void
    {
        ['id' => $id] = $this->arrangeRunnableImport();
        // The first run stores one interval.
        $this->handler->__invoke($this->messageFor($id, $this->lifecycle->register($id, ImportRunTrigger::Console)));
        $second = $this->lifecycle->register($id, ImportRunTrigger::Console);

        $this->handler->__invoke($this->messageFor($id, $second));

        $this->em->clear();
        self::assertSame(1, $this->intervalCount($id));
        self::assertSame(2, $this->imports->find($id)?->getRunCount());
    }

    public function testUnreadableFileAfterAnEarlierRunEndsTheRunWithAProcessingError(): void
    {
        ['id' => $id, 'path' => $path] = $this->arrangeRunnableImport();
        // The first run stores one interval; then the file is emptied.
        $this->handler->__invoke($this->messageFor($id, $this->lifecycle->register($id, ImportRunTrigger::Console)));
        \file_put_contents($path, '');
        $second = $this->lifecycle->register($id, ImportRunTrigger::Console);

        $this->handler->__invoke($this->messageFor($id, $second));

        $stored = $this->storedRun($second);
        self::assertSame(ImportRunStatus::Failed, $stored->getStatus());
        self::assertSame(ImportRunReasonCode::ProcessingError, $stored->getReasonCode());
        self::assertSame(0, $this->intervalCount($id), 'The earlier run\'s intervals were cleaned up.');
    }

    public function testAFileWithoutRequiredColumnsEndsAsFormatUnsupportedAndKeepsTheEarlierIntervals(): void
    {
        ['id' => $id, 'path' => $path] = $this->arrangeRunnableImport();
        // The first run stores one interval.
        $this->handler->__invoke($this->messageFor($id, $this->lifecycle->register($id, ImportRunTrigger::Console)));
        // #1005: a file of another layout (two columns only) on a reprocess.
        \file_put_contents($path, "\"Spalte A\";\"Spalte B\"\n\"1\";\"2\"\n");
        $second = $this->lifecycle->register($id, ImportRunTrigger::Console);

        $this->handler->__invoke($this->messageFor($id, $second));

        $stored = $this->storedRun($second);
        self::assertSame(ImportRunStatus::Failed, $stored->getStatus());
        self::assertSame(ImportRunReasonCode::FormatUnsupported, $stored->getReasonCode());
        self::assertSame(1, $this->intervalCount($id), 'The earlier run\'s intervals stay.');
        // #1993: the profile describes the file of the failed run.
        self::assertSame(2, $this->imports->find($id)?->getFormatProfile()?->headerColumns);
    }

    public function testRunAboveTheRejectionLimitDiscardsItsIntervalsAndKeepsTheRejects(): void
    {
        // 1 valid + 1 rejected row (unknown department): 50 % rejected.
        ['id' => $id] = $this->arrangeRunnableImport(self::VALID_ROW.self::UNKNOWN_DEPARTMENT_ROW);
        $run = $this->lifecycle->register($id, ImportRunTrigger::Console);

        $this->handler->__invoke($this->messageFor($id, $run));

        $this->em->clear();
        $import = $this->imports->find($id);
        self::assertInstanceOf(Import::class, $import);
        self::assertSame(ImportStatus::FAILED, $import->getStatus());
        self::assertSame(2, $import->getRowCount());
        self::assertSame(1, $import->getRowsRejected());
        self::assertSame(0, $this->intervalCount($id));
        self::assertSame(1, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM import_reject WHERE import_id = ?', [$id]));
    }

    public function testRetryableErrorIsRethrownAndLeavesTheRunOpen(): void
    {
        ['id' => $id] = $this->arrangeRunnableImport();
        $run = $this->lifecycle->register($id, ImportRunTrigger::Console);
        $context = $this->lifecycle->start($this->messageFor($id, $run));
        self::assertInstanceOf(ImportRunContext::class, $context);
        $deadlock = new DeadlockException(new class('deadlock detected') extends AbstractException {
        }, null);

        // try/catch instead of expectException: the run state is checked after the rethrow.
        try {
            new \ReflectionMethod(ImportClosuresMessageHandler::class, 'handleRunError')
                ->invoke($this->handler, $context, $deadlock, 10);
            self::fail('A retryable error must be rethrown.');
        } catch (DeadlockException $e) {
            self::assertSame($deadlock, $e);
        }

        self::assertSame(ImportRunStatus::Running, $this->storedRun($run)->getStatus());
    }

    #[DoesNotPerformAssertions]
    public function testRunOfAMissingImportIsIgnored(): void
    {
        new \ReflectionMethod(ImportClosuresMessageHandler::class, 'processRun')
            ->invoke($this->handler, new ImportRunContext(2_147_483_647, Uuid::v7()));
    }

    public function testRunThatIsSupersededBeforeItsFirstCommitWritesNothing(): void
    {
        ['id' => $id] = $this->arrangeRunnableImport();
        $runA = $this->lifecycle->register($id, ImportRunTrigger::Console);
        $contextA = $this->lifecycle->start($this->messageFor($id, $runA));
        self::assertInstanceOf(ImportRunContext::class, $contextA);
        $this->lifecycle->register($id, ImportRunTrigger::Console);

        new \ReflectionMethod(ImportClosuresMessageHandler::class, 'processRun')
            ->invoke($this->handler, $contextA);

        $this->em->clear();
        self::assertSame(ImportStatus::PENDING, $this->imports->find($id)?->getStatus());
        self::assertSame(0, $this->intervalCount($id));
    }

    public function testImportWithoutFilePathCannotStart(): void
    {
        ['id' => $id] = $this->arrangeRunnableImport();
        $import = $this->imports->find($id);
        self::assertInstanceOf(Import::class, $import);
        new \ReflectionProperty($import, 'filePath')->setValue($import, null);

        $reason = new \ReflectionMethod(ImportClosuresMessageHandler::class, 'resolveSourceFile')
            ->invoke($this->handler, $import, null);

        self::assertSame(ImportRunReasonCode::MissingFilePath, $reason);
    }

    public function testRunFailureMarksTheImportFailedAndRethrows(): void
    {
        $owner = $this->participant();
        $hospital = $this->hospitalOwnedBy($owner);
        $import = $this->em->find(Import::class, $this->persistImport($owner, $hospital, ImportType::CLOSURE, TestImportStorage::storedPath(self::getContainer(), 'unused.csv')));
        self::assertInstanceOf(Import::class, $import);
        $reader = new class implements RowReaderInterface {
            public function rows(): iterable
            {
                return [];
            }

            public function header(): ?array
            {
                return null;
            }

            public function rowsAssoc(): iterable
            {
                throw new \RuntimeException('closure row reader failed');
            }
        };
        $profile = new ClosureHospitalGuard()->profile(
            (int) $hospital->getId(),
            [(int) $hospital->getId() => (string) $hospital->getName()],
            [],
            new ShortNameRowCheck((int) $hospital->getId(), []),
        );

        // try/catch instead of expectException: the import state is checked after the rethrow.
        try {
            $this->handler->run($import, $reader, $this->createStub(RejectWriterInterface::class), $profile);
            self::fail('The reader error must be rethrown.');
        } catch (\RuntimeException $e) {
            self::assertSame('closure row reader failed', $e->getMessage());
        }

        self::assertSame(ImportStatus::FAILED, $this->imports->find($import->getId())?->getStatus());
    }

    public function testImportWithoutCreatorHasTheMissingCreatorReason(): void
    {
        $withoutCreator = new Import()->setType(ImportType::CLOSURE);

        $reason = new \ReflectionMethod(ImportClosuresMessageHandler::class, 'resolvePermissionFailure')
            ->invoke($this->handler, $withoutCreator, null);

        self::assertSame(ImportRunReasonCode::MissingCreator, $reason);
    }

    public function testImportWithoutHospitalHasTheMissingHospitalReason(): void
    {
        $creator = $this->participant();
        $withoutHospital = new Import()
            ->setType(ImportType::CLOSURE)
            ->setCreatedBy($this->em->getReference(User::class, $creator->getId()));

        $reason = new \ReflectionMethod(ImportClosuresMessageHandler::class, 'resolvePermissionFailure')
            ->invoke($this->handler, $withoutHospital, null);

        self::assertSame(ImportRunReasonCode::MissingHospital, $reason);
    }

    private function listenForOutcomes(): void
    {
        $dispatcher = self::getContainer()->get(EventDispatcherInterface::class);
        $dispatcher->addListener(ImportCompleted::class, function (ImportCompleted $event): void {
            $this->completed[] = $event->importId;
        });
        $dispatcher->addListener(ImportFailed::class, function (ImportFailed $event): void {
            $this->failed[] = $event->importId;
        });
    }

    private function messageFor(int $importId, ImportRun $run): ImportClosuresMessage
    {
        return new ImportClosuresMessage($importId, $run->getId()->toRfc4122());
    }

    private function storedRun(ImportRun $run): ImportRun
    {
        $this->em->clear();
        $stored = self::getContainer()->get(ImportRunRepository::class)->find($run->getId());
        self::assertInstanceOf(ImportRun::class, $stored);

        return $stored;
    }

    private function intervalCount(int $importId): int
    {
        return \count($this->em->getRepository(ClosureInterval::class)->findBy(['import' => $importId]));
    }

    /**
     * @return array{id: int, path: string}
     */
    private function arrangeRunnableImport(string $rows = self::VALID_ROW): array
    {
        $owner = $this->participant();
        $hospital = $this->hospitalOwnedBy($owner, 'Closure Handler Hospital');
        SpecialityFactory::createOne(['name' => 'Innere Medizin']);
        DepartmentFactory::createOne(['name' => 'Kardiologie']);
        $storedPath = $this->writeImportFile(self::HEADER.$rows);

        return [
            'id' => $this->persistImport($owner, $hospital, ImportType::CLOSURE, $storedPath),
            'path' => $this->projectDir().'/'.$storedPath,
        ];
    }

    /**
     * @return string the path relative to the project directory, as uploads store it
     */
    private function writeImportFile(string $content): string
    {
        $importsBaseDir = (string) self::getContainer()->getParameter('app.imports_base_dir');
        $absolutePath = $importsBaseDir.'/_tests/closure-handler/'.bin2hex(random_bytes(4)).'/closure.csv';
        new Filesystem()->dumpFile($absolutePath, $content);

        return Path::makeRelative($absolutePath, $this->projectDir());
    }

    /**
     * A stored path inside the imports base directory whose file was never written.
     */
    private function missingFile(): string
    {
        return TestImportStorage::storedPath(self::getContainer(), '_tests/closure-handler/never-written.csv');
    }

    private function projectDir(): string
    {
        return (string) self::getContainer()->getParameter('kernel.project_dir');
    }

    private function participant(): User
    {
        return UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
    }

    private function hospitalOwnedBy(User $owner, string $name = 'Closure Permission Hospital'): Hospital
    {
        $state = StateFactory::createOne();

        return HospitalFactory::createOne([
            'name' => $name,
            'owner' => $owner,
            'state' => $state,
            'dispatchArea' => DispatchAreaFactory::createOne(['state' => $state]),
        ]);
    }

    private function persistImport(User $creator, Hospital $hospital, ImportType $type, string $filePath): int
    {
        $import = new Import()
            ->setName('Closure handler')
            ->setHospital($this->em->getReference(Hospital::class, $hospital->getId()))
            ->setCreatedBy($this->em->getReference(User::class, $creator->getId()))
            ->setType($type)
            ->setStatus(ImportStatus::PENDING)
            ->setFilePath($filePath)
            ->setFileExtension('csv')
            ->setFileMimeType('text/csv')
            ->setFileSize(10)
            ->setRunCount(0)
            ->setRunTime(0)
            ->setRowCount(0);
        $this->em->persist($import);
        $this->em->flush();

        return (int) $import->getId();
    }
}
