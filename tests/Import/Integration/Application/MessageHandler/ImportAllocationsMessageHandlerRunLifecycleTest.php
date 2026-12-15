<?php

declare(strict_types=1);

namespace App\Tests\Import\Integration\Application\MessageHandler;

use App\Import\Application\Contracts\RowReaderInterface;
use App\Import\Application\DTO\ImportRunContext;
use App\Import\Application\Event\ImportCompleted;
use App\Import\Application\Event\ImportFailed;
use App\Import\Application\Exception\ImportRunSupersededException;
use App\Import\Application\Message\ImportAllocationsMessage;
use App\Import\Application\MessageHandler\ImportAllocationsMessageHandler;
use App\Import\Application\Service\ImportPreviousRunCleanupService;
use App\Import\Application\Service\ImportRunCommitGuard;
use App\Import\Application\Service\ImportRunLifecycle;
use App\Import\Domain\Entity\ImportRun;
use App\Import\Domain\Enum\ImportRunReasonCode;
use App\Import\Domain\Enum\ImportRunStatus;
use App\Import\Domain\Enum\ImportRunTrigger;
use App\Import\Domain\Enum\ImportStatus;
use App\Import\Infrastructure\Repository\ImportRunRepository;
use App\Tests\Import\Doubles\InMemoryRejectWriter;
use App\User\Domain\Factory\UserFactory;
use Doctrine\DBAL\Driver\AbstractException;
use Doctrine\DBAL\Exception\DeadlockException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * Messages with a run id go through the run lifecycle; legacy messages without one are processed as before runs
 * existed. Fixture: the single allocation row of the base class, so a successful run writes 1 allocation.
 */
final class ImportAllocationsMessageHandlerRunLifecycleTest extends ImportAllocationsMessageHandlerTestCase
{
    private ImportRunLifecycle $lifecycle;
    private ImportRunRepository $runs;

    /** @var list<ImportCompleted> */
    private array $completed = [];

    /** @var list<ImportFailed> */
    private array $failed = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $container = self::getContainer();
        $this->lifecycle = $container->get(ImportRunLifecycle::class);
        $this->runs = $container->get(ImportRunRepository::class);

        $dispatcher = $container->get(EventDispatcherInterface::class);
        $dispatcher->addListener(ImportCompleted::class, function (ImportCompleted $event): void {
            $this->completed[] = $event;
        });
        $dispatcher->addListener(ImportFailed::class, function (ImportFailed $event): void {
            $this->failed[] = $event;
        });
    }

    public function testRunMessageCompletesTheRunAndDispatchesTheOutcomeOnce(): void
    {
        ['id' => $id] = $this->arrangeSingleRowSuccessfulCsvImport();
        $run = $this->lifecycle->register($id, ImportRunTrigger::Console);
        $message = new ImportAllocationsMessage($id, $run->getId()->toRfc4122());

        // Delivered twice on purpose: the second delivery of an ended run must change nothing.
        $this->handler()->__invoke($message);
        $this->handler()->__invoke($message);

        self::assertCount(1, $this->completed);
        self::assertSame($run->getId()->toRfc4122(), $this->completed[0]->runId);
        $this->em->clear();
        $stored = $this->storedRun($run);
        self::assertSame(ImportRunStatus::Completed, $stored->getStatus());
        self::assertSame(1, $stored->getRowsTotal());
        self::assertSame(1, $stored->getRowsOk());
        self::assertSame(0, $stored->getRowsRejected());
        self::assertNotNull($stored->getStartedAt());
        self::assertNotNull($stored->getFinishedAt());
        self::assertNull($stored->getReasonCode());
        $import = $this->imports->find($id);
        self::assertNotNull($import);
        self::assertSame(ImportStatus::COMPLETED, $import->getStatus());
        self::assertSame(1, $import->getRunCount());
        self::assertSame(1, $this->countAllocationsForImport($id));
    }

    public function testMessageOfASupersededRunIsAcknowledgedWithoutProcessing(): void
    {
        ['id' => $id] = $this->arrangeSingleRowSuccessfulCsvImport();
        $old = $this->lifecycle->register($id, ImportRunTrigger::Console);
        $current = $this->lifecycle->register($id, ImportRunTrigger::Console);

        $this->handler()->__invoke(new ImportAllocationsMessage($id, $old->getId()->toRfc4122()));

        $this->em->clear();
        self::assertSame(0, $this->countAllocationsForImport($id));
        self::assertSame(ImportStatus::PENDING, $this->imports->find($id)?->getStatus());
        self::assertSame(ImportRunStatus::Superseded, $this->storedRun($old)->getStatus());
        self::assertSame(ImportRunStatus::Queued, $this->storedRun($current)->getStatus());
        self::assertSame(0, $this->countJobRunsForImport($id), 'A stale message records no job run.');
    }

    public function testMissingFileEndsTheRunAsFailedWithAReasonCode(): void
    {
        ['id' => $id, 'csvPath' => $csvPath] = $this->arrangeSingleRowSuccessfulCsvImport();
        \unlink($csvPath);
        $run = $this->lifecycle->register($id, ImportRunTrigger::Console);

        $this->handler()->__invoke(new ImportAllocationsMessage($id, $run->getId()->toRfc4122()));

        self::assertCount(1, $this->failed);
        self::assertSame(ImportRunReasonCode::FileNotFound, $this->failed[0]->reasonCode);
        self::assertStringNotContainsString($csvPath, (string) $this->failed[0]->reason, 'Reasons never contain paths or exception messages.');
        $this->em->clear();
        self::assertSame(ImportRunReasonCode::FileNotFound, $this->storedRun($run)->getReasonCode());
        self::assertSame(ImportStatus::FAILED, $this->imports->find($id)?->getStatus());
    }

    public function testRetryableErrorIsRethrownAndLeavesTheRunAndItsRowsInPlace(): void
    {
        $persister = $this->hookPersister();
        ['id' => $id] = $this->arrangeSingleRowSuccessfulCsvImport();
        $run = $this->lifecycle->register($id, ImportRunTrigger::Console);
        $deadlock = new DeadlockException(new class('deadlock detected') extends AbstractException {
        }, null);
        $persister->afterNextFlush(static fn (): never => throw $deadlock);

        // The state after the rethrown error is the point of the test, so the error is caught here.
        try {
            $this->handler()->__invoke(new ImportAllocationsMessage($id, $run->getId()->toRfc4122()));
            self::fail('A retryable error must be rethrown.');
        } catch (DeadlockException $e) {
            self::assertSame($deadlock, $e);
        }

        $this->em->clear();
        self::assertSame(ImportRunStatus::Running, $this->storedRun($run)->getStatus());
        self::assertSame(1, $this->countAllocationsForImport($id), 'The rows stay until Messenger gives up.');
    }

    public function testUnreadableFileEndsTheRunWithAProcessingError(): void
    {
        ['id' => $id, 'csvPath' => $csvPath] = $this->arrangeSingleRowSuccessfulCsvImport();
        \file_put_contents($csvPath, '');
        $run = $this->lifecycle->register($id, ImportRunTrigger::Console);

        $this->handler()->__invoke(new ImportAllocationsMessage($id, $run->getId()->toRfc4122()));

        $this->em->clear();
        $stored = $this->storedRun($run);
        self::assertSame(ImportRunStatus::Failed, $stored->getStatus());
        self::assertSame(ImportRunReasonCode::ProcessingError, $stored->getReasonCode());
        self::assertSame(ImportStatus::FAILED, $this->imports->find($id)?->getStatus());
    }

    public function testRedeliveredRunRemovesItsEarlierChunksBeforeProcessingAgain(): void
    {
        ['id' => $id] = $this->arrangeSingleRowSuccessfulCsvImport();
        $run = $this->lifecycle->register($id, ImportRunTrigger::Console);
        $message = new ImportAllocationsMessage($id, $run->getId()->toRfc4122());
        $this->handler()->__invoke($message);
        // A worker that committed its chunks and then crashed before the run ended.
        $this->em->getConnection()->executeStatement(
            "UPDATE import_run SET status = 'running', finished_at = NULL WHERE id = :id",
            ['id' => $run->getId()->toRfc4122()],
        );
        $this->em->getConnection()->executeStatement('UPDATE import SET run_count = 0 WHERE id = :id', ['id' => $id]);
        $this->em->clear();

        $this->handler()->__invoke($message);

        $this->em->clear();
        self::assertSame(1, $this->countAllocationsForImport($id), 'The redelivery must not duplicate allocations.');
        self::assertSame(ImportRunStatus::Completed, $this->storedRun($run)->getStatus());
    }

    public function testRunSupersededBeforeItsFirstCommitWritesNothing(): void
    {
        ['id' => $id] = $this->arrangeSingleRowSuccessfulCsvImport();
        $runA = $this->lifecycle->register($id, ImportRunTrigger::Console);
        $contextA = $this->lifecycle->start(new ImportAllocationsMessage($id, $runA->getId()->toRfc4122()));
        self::assertInstanceOf(ImportRunContext::class, $contextA);
        // Run B is registered on another worker after run A has started. Every collaborator the handler calls between
        // start() and its first commit is final, so run A is processed directly instead of through __invoke().
        $this->lifecycle->register($id, ImportRunTrigger::Console);

        new \ReflectionMethod(ImportAllocationsMessageHandler::class, 'processRun')
            ->invoke($this->handler(), $contextA);

        $this->em->clear();
        self::assertSame(0, $this->countAllocationsForImport($id));
        self::assertSame(ImportStatus::PENDING, $this->imports->find($id)?->getStatus());
        self::assertSame(ImportRunStatus::Superseded, $this->storedRun($runA)->getStatus());
        self::assertSame(
            ['superseded'],
            $this->em->getConnection()->fetchFirstColumn('SELECT status FROM job_run WHERE import_run_id = ?', [$runA->getId()->toRfc4122()]),
        );
    }

    public function testSupersededRunCannotDeleteDataOfANewerRun(): void
    {
        ['id' => $id] = $this->arrangeSingleRowSuccessfulCsvImport();
        $this->processInNewRun($id);
        // Run A claims its message, then run B is registered (e.g. on another worker) before A cleans up.
        $runA = $this->lifecycle->register($id, ImportRunTrigger::Console);
        $contextA = $this->lifecycle->start(new ImportAllocationsMessage($id, $runA->getId()->toRfc4122()));
        self::assertInstanceOf(ImportRunContext::class, $contextA);
        $this->lifecycle->register($id, ImportRunTrigger::Console);
        $guard = self::getContainer()->get(ImportRunCommitGuard::class);
        $guard->activate($contextA);
        $import = $this->imports->find($id);
        self::assertNotNull($import);

        // The data after the refused cleanup is the point of the test, so the exception is caught here.
        try {
            self::getContainer()->get(ImportPreviousRunCleanupService::class)->cleanup($import);
            self::fail('The superseded run must not clean up.');
        } catch (ImportRunSupersededException) {
        } finally {
            $guard->deactivate();
        }

        $this->em->clear();
        self::assertSame(1, $this->countAllocationsForImport($id), 'Data is kept for the newer run.');
    }

    public function testUploadOfACreatorWithoutImportPermissionEndsTheRunAsFailed(): void
    {
        $id = $this->arrangeImportOfACreatorWithoutPermission();
        $run = $this->lifecycle->register($id, ImportRunTrigger::Upload);

        $this->handler()->__invoke(new ImportAllocationsMessage($id, $run->getId()->toRfc4122()));

        $this->em->clear();
        self::assertSame(ImportRunReasonCode::MissingImportPermission, $this->storedRun($run)->getReasonCode());
        self::assertSame(ImportStatus::FAILED, $this->imports->find($id)?->getStatus());
    }

    public function testReprocessChecksTheUserWhoStartsItInsteadOfTheCreator(): void
    {
        // #2545: the creator lost the import permission, an administrator reprocesses the import.
        $id = $this->arrangeImportOfACreatorWithoutPermission();
        $admin = UserFactory::createOne(['username' => 'reprocessing-admin', 'roles' => ['ROLE_USER', 'ROLE_ADMIN']]);
        $run = $this->lifecycle->register($id, ImportRunTrigger::Reprocess, (int) $admin->getId());

        $this->handler()->__invoke(new ImportAllocationsMessage($id, $run->getId()->toRfc4122()));

        $this->em->clear();
        self::assertSame(ImportRunStatus::Completed, $this->storedRun($run)->getStatus());
    }

    public function testReprocessByAUserWithoutImportPermissionEndsTheRunAsFailed(): void
    {
        ['id' => $id] = $this->arrangeSingleRowSuccessfulCsvImport();
        $outsider = UserFactory::createOne(['username' => 'no-permission']);
        $run = $this->lifecycle->register($id, ImportRunTrigger::Reprocess, (int) $outsider->getId());

        $this->handler()->__invoke(new ImportAllocationsMessage($id, $run->getId()->toRfc4122()));

        $this->em->clear();
        self::assertSame(ImportRunReasonCode::MissingImportPermission, $this->storedRun($run)->getReasonCode());
    }

    public function testConsoleRunNeedsNoImportPermission(): void
    {
        $id = $this->arrangeImportOfACreatorWithoutPermission();
        $run = $this->lifecycle->register($id, ImportRunTrigger::Console);

        $this->handler()->__invoke(new ImportAllocationsMessage($id, $run->getId()->toRfc4122()));

        $this->em->clear();
        self::assertSame(ImportRunStatus::Completed, $this->storedRun($run)->getStatus());
    }

    public function testFilePathOutsideTheImportsBaseEndsTheRunAsFailed(): void
    {
        $id = $this->arrangeImportWithFilePath('/etc/passwd');
        $run = $this->lifecycle->register($id, ImportRunTrigger::Console);

        $this->handler()->__invoke(new ImportAllocationsMessage($id, $run->getId()->toRfc4122()));

        $this->em->clear();
        self::assertSame(ImportRunReasonCode::InvalidFilePath, $this->storedRun($run)->getReasonCode());
        self::assertSame(ImportStatus::FAILED, $this->imports->find($id)?->getStatus());
    }

    #[DataProvider('messagesForAnUnknownImport')]
    public function testMessageForAnUnknownImportIsAcknowledged(ImportAllocationsMessage $message): void
    {
        $this->handler()->__invoke($message);

        self::assertSame([], $this->completed);
        self::assertSame([], $this->failed);
    }

    /**
     * @return iterable<string, array{ImportAllocationsMessage}>
     */
    public static function messagesForAnUnknownImport(): iterable
    {
        yield 'legacy message' => [new ImportAllocationsMessage(2_147_483_647)];
        yield 'run message' => [new ImportAllocationsMessage(2_147_483_647, '0190f2b6-5c3a-7000-8000-000000000001')];
    }

    public function testImportWithoutFilePathCannotStart(): void
    {
        ['id' => $id] = $this->arrangeSingleRowSuccessfulCsvImport();
        $import = $this->imports->find($id);
        self::assertNotNull($import);
        // The column is not nullable, so only an import in memory can lack the path.
        new \ReflectionProperty($import, 'filePath')->setValue($import, null);

        $reason = new \ReflectionMethod(ImportAllocationsMessageHandler::class, 'resolveSourceFile')
            ->invoke($this->handler(), $import, null);

        self::assertSame(ImportRunReasonCode::MissingFilePath, $reason);
        $this->em->clear();
    }

    public function testLegacyMessageIsProcessedWithoutCreatingARun(): void
    {
        ['id' => $id] = $this->arrangeSingleRowSuccessfulCsvImport();

        $this->handler()->__invoke(new ImportAllocationsMessage($id));

        self::assertSame([], $this->runs->findByImportId($id));
        self::assertSame(ImportStatus::COMPLETED, $this->imports->find($id)?->getStatus());
        self::assertSame([$id], array_map(static fn (ImportCompleted $event): int => $event->importId, $this->completed));
        self::assertSame([], $this->failed);
    }

    public function testLegacyMessageOverTheRejectionLimitReportsTheRejectedRows(): void
    {
        ['id' => $sourceId, 'csvPath' => $csvPath] = $this->arrangeSingleRowSuccessfulCsvImport();
        // 1 valid + 1 rejected row: 50 % rejected.
        $id = $this->arrangeImportOfSameHospital($sourceId, $this->csvWithRejectedRows($csvPath, 1));

        $this->handler()->__invoke(new ImportAllocationsMessage($id));

        self::assertSame([], $this->completed);
        self::assertCount(1, $this->failed);
        self::assertSame($id, $this->failed[0]->importId);
        self::assertSame('Import exceeded the maximum allowed rejection ratio (1 of 2 rows rejected).', $this->failed[0]->reason);
        self::assertSame(ImportStatus::FAILED, $this->imports->find($id)?->getStatus());
    }

    public function testLegacyMessageReplacesTheRowsAndTheAssessmentOfTheEarlierRun(): void
    {
        ['id' => $id] = $this->arrangeSingleRowSuccessfulCsvImport(withAssessment: true);
        $this->handler()->__invoke(new ImportAllocationsMessage($id));

        $this->handler()->__invoke(new ImportAllocationsMessage($id));

        self::assertSame(1, $this->countAllocationsForImport($id));
        self::assertSame(1, $this->countAssessmentsForImport($id));
        $this->em->clear();
        self::assertSame(2, $this->imports->find($id)?->getRunCount());
    }

    public function testLegacyMessageWithFilePathOutsideTheImportsBaseMarksTheImportFailed(): void
    {
        $id = $this->arrangeImportWithFilePath('/etc/passwd');

        $this->handler()->__invoke(new ImportAllocationsMessage($id));

        self::assertCount(1, $this->failed);
        self::assertSame(ImportRunReasonCode::InvalidFilePath->describe(), $this->failed[0]->reason);
        self::assertNull($this->failed[0]->runId);
        self::assertSame(ImportStatus::FAILED, $this->imports->find($id)?->getStatus());
    }

    public function testLegacyMessageWithUnreadableFileIsRetriedAsBefore(): void
    {
        ['id' => $id, 'csvPath' => $csvPath] = $this->arrangeSingleRowSuccessfulCsvImport();
        \file_put_contents($csvPath, '');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('File is empty');

        $this->handler()->__invoke(new ImportAllocationsMessage($id));
    }

    public function testLegacyRunMarksTheImportFailedAndRethrowsReaderErrors(): void
    {
        ['id' => $id] = $this->arrangeSingleRowSuccessfulCsvImport();
        $import = $this->imports->find($id);
        self::assertNotNull($import);
        $reader = $this->createStub(RowReaderInterface::class);
        $reader->method('rowsAssoc')->willThrowException(new \RuntimeException('reader failed'));

        // The import status after the rethrown error is part of the behaviour, so the error is caught here.
        try {
            $this->handler()->run($import, $reader, new InMemoryRejectWriter());
            self::fail('The reader error must be rethrown.');
        } catch (\RuntimeException $e) {
            self::assertSame('reader failed', $e->getMessage());
        }

        $this->em->clear();
        self::assertSame(ImportStatus::FAILED, $this->imports->find($id)?->getStatus());
    }

    private function arrangeImportOfACreatorWithoutPermission(): int
    {
        ['id' => $id] = $this->arrangeSingleRowSuccessfulCsvImport();
        $outsider = UserFactory::createOne(['username' => 'former-uploader']);
        $this->em->getConnection()->executeStatement('UPDATE import SET created_by_id = ? WHERE id = ?', [$outsider->getId(), $id]);

        return $id;
    }

    private function arrangeImportWithFilePath(string $filePath): int
    {
        ['id' => $id] = $this->arrangeSingleRowSuccessfulCsvImport();
        $this->em->getConnection()->executeStatement('UPDATE import SET file_path = ? WHERE id = ?', [$filePath, $id]);
        $this->em->clear();

        return $id;
    }

    private function countJobRunsForImport(int $importId): int
    {
        return (int) $this->em->getConnection()->fetchOne("SELECT COUNT(*) FROM job_run WHERE job = 'allocation_import' AND import_id = ?", [$importId]);
    }

    private function storedRun(ImportRun $run): ImportRun
    {
        $stored = $this->runs->find($run->getId());
        self::assertInstanceOf(ImportRun::class, $stored);

        return $stored;
    }
}
