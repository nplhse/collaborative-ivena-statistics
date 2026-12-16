<?php

declare(strict_types=1);

namespace App\Import\Application\MessageHandler;

use App\Import\Application\Audit\ImportRunSuppressedAuditClasses;
use App\Import\Application\Contracts\ImportRunTelemetryInterface;
use App\Import\Application\Contracts\RejectWriterInterface;
use App\Import\Application\Contracts\RowReaderInterface;
use App\Import\Application\DTO\ImportRunContext;
use App\Import\Application\DTO\ImportRunOutcome;
use App\Import\Application\DTO\ImportSummary;
use App\Import\Application\Event\ImportCompleted;
use App\Import\Application\Event\ImportFailed;
use App\Import\Application\Exception\ImportFilePathOutsideBaseException;
use App\Import\Application\Exception\ImportRunSupersededException;
use App\Import\Application\Factory\AllocationImporterFactory;
use App\Import\Application\Factory\RejectWriterFactory;
use App\Import\Application\Factory\RowReaderFactory;
use App\Import\Application\Message\ImportAllocationsMessage;
use App\Import\Application\Message\RefreshHospitalShortNamesMessage;
use App\Import\Application\Service\ImportAllocationDeduplicationService;
use App\Import\Application\Service\ImportDataCoverageCalculator;
use App\Import\Application\Service\ImportExportPeriodDeriver;
use App\Import\Application\Service\ImportFileStorage;
use App\Import\Application\Service\ImportPreviousRunCleanupService;
use App\Import\Application\Service\ImportRunCommitGuard;
use App\Import\Application\Service\ImportRunErrorClassifier;
use App\Import\Application\Service\ImportRunLifecycle;
use App\Import\Application\Service\ImportRunPermissionCheck;
use App\Import\Application\ShortName\ShortNameRowCheck;
use App\Import\Application\ShortName\ShortNameRowCheckFactory;
use App\Import\Application\Structure\ImportFileStructureGuard;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\Enum\ImportRunReasonCode;
use App\Import\Domain\Enum\ImportRunStatus;
use App\Import\Domain\Enum\ImportStatus;
use App\Import\Domain\Enum\ImportType;
use App\Import\Domain\Service\ImportEvaluation;
use App\Import\Domain\ValueObject\ImportShortNameReport;
use App\Import\Infrastructure\Repository\ImportRepository;
use App\Shared\Application\DateTime\DurationClockInterface;
use App\Shared\Infrastructure\Audit\AuditContext;
use App\Shared\Infrastructure\Audit\Entity\AuditEntry;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

#[AsMessageHandler]
final readonly class ImportAllocationsMessageHandler
{
    /** @psalm-suppress PossiblyUnusedMethod */
    public function __construct(
        private ImportRepository $importRepository,
        private EntityManagerInterface $em,
        private AllocationImporterFactory $importFactory,
        private RowReaderFactory $rowReaderFactory,
        private RejectWriterFactory $rejectWriterFactory,
        #[Target('import')]
        private LoggerInterface $importLogger,
        private EventDispatcherInterface $dispatcher,
        private ImportPreviousRunCleanupService $previousRunCleanupService,
        private ImportAllocationDeduplicationService $deduplicationService,
        private ImportRunPermissionCheck $runPermissionCheck,
        private AuditContext $auditContext,
        private ManagerRegistry $managerRegistry,
        private ImportFileStorage $fileStorage,
        private ImportRunLifecycle $runLifecycle,
        private ImportFileStructureGuard $structureGuard,
        private ImportRunCommitGuard $commitGuard,
        private ImportExportPeriodDeriver $exportPeriodDeriver,
        private ImportDataCoverageCalculator $dataCoverageCalculator,
        private ImportRunTelemetryInterface $telemetry,
        private DurationClockInterface $durations,
        private ShortNameRowCheckFactory $shortNameRowCheckFactory,
        private MessageBusInterface $bus,
    ) {
    }

    public function __invoke(ImportAllocationsMessage $message): void
    {
        if (null === $message->runId) {
            $this->importLogger->warning('notification.import_run.legacy_message', [
                'id' => $message->importId,
                'message' => ImportAllocationsMessage::class,
            ]);
            $this->processLegacyMessage($message->importId);

            return;
        }

        $context = $this->runLifecycle->start($message);
        if (!$context instanceof ImportRunContext) {
            return;
        }

        $this->processRun($context);
    }

    /** @psalm-suppress PossiblyUnusedReturnValue */
    public function run(Import $import, RowReaderInterface $reader, RejectWriterInterface $writer): ImportSummary
    {
        $started = $this->durations->start();
        $summary = ImportSummary::empty();

        try {
            $importer = $this->importFactory->create($reader, $writer, $this->shortNameRowCheck($import));
            $summary = $importer->import($import);

            $this->entityManager()->clear();
            $fresh = $this->importRepository->find($import->getId());
            if (!$fresh instanceof Import) {
                throw new \RuntimeException('Import not found after refresh');
            }

            $summary = $this->applyResult($fresh, $summary, $writer, $this->runtimeSince($started));

            $this->flushWithImportIntent('import.run.finished', $fresh);

            return $summary;
        } catch (\Throwable $e) {
            $runtimeMs = $this->runtimeSince($started);

            $importId = $import->getId();
            if (null !== $importId) {
                $this->entityManager();
                $import = $this->importRepository->find($importId) ?? $import;
            }

            $import->markAsFailed(
                $runtimeMs,
                $summary->total,
                $summary->ok,
                $summary->rejected,
            );
            $this->flushWithImportIntent(AuditEntry::INTENT_IMPORT_RUN_FAILED, $import, ['reason' => $e->getMessage()]);

            $this->importLogger->error('import.failed.precondition', [
                'id' => $import->getId(),
                'reason' => $e->getMessage(),
            ]);

            throw $e;
        }
    }

    /**
     * Processes one run. Non-retryable errors end the run as failed; retryable errors are rethrown
     * so Messenger retries the message with the same run.
     */
    private function processRun(ImportRunContext $context): void
    {
        $import = $this->importRepository->find($context->importId);
        // Defensive: ImportRunLifecycle::start() already returned no context for a missing import. The guard narrows
        // find()'s nullable result and only matters if the import is deleted between start() and this read.
        if (!$import instanceof Import) {
            $this->importLogger->error('import.not_found', ['id' => $context->importId]);

            return;
        }

        $this->telemetry->begin($context, $import);
        $source = $this->resolveSourceFile($import, $context->runId);
        if ($source instanceof ImportRunReasonCode) {
            $failed = $this->runLifecycle->fail($context, $source);
            $this->telemetry->end($failed ? ImportRunStatus::Failed->value : ImportRunStatus::Superseded->value);

            return;
        }

        // #1005: a layout the importer does not understand ends the run before any row is mapped. The same read puts
        // the format profile of the file on the import (#1993); a passing run writes it with markAsRunning() below.
        $unsupported = $this->structureGuard->failUnsupported($context, $source, ImportType::ALLOCATION, $import);
        if (null !== $unsupported) {
            $this->telemetry->end($unsupported ? ImportRunStatus::Failed->value : ImportRunStatus::Superseded->value);

            return;
        }

        $started = $this->durations->start();
        $status = ImportRunStatus::Failed->value;
        $error = null;
        $this->auditContext->pushSuppressedEntityAudit(ImportRunSuppressedAuditClasses::fqcnList());
        $this->commitGuard->activate($context);
        try {
            // A resumed run may have committed chunks before it failed; remove them like a previous run's data.
            // The cleanup is a guarded commit, so it never deletes data of a newer run.
            if ($import->hasRunBefore() || $context->resumed) {
                $this->telemetry->startSpan('import.cleanup');
                $this->cleanupPreviousRun($import);
                $this->telemetry->finishSpan();
            }

            $import->markAsRunning();
            $this->flushWithImportIntent('import.run.started', $import);

            $reader = $this->telemetry->timedReader($this->rowReaderFactory->createFromCsvFile($source));
            $writer = $this->telemetry->timedRejectWriter($this->rejectWriterFactory->create());
            $writer->start($import);

            $this->telemetry->startRows();
            $summary = $this->importFactory->create($reader, $writer, $this->shortNameRowCheck($import))->import($import);
            $this->telemetry->rowsImported($summary);
            $runtimeMs = $this->runtimeSince($started);

            $this->telemetry->startSpan('import.finish');
            $outcome = $this->runLifecycle->finish(
                $context,
                function (Import $fresh) use ($summary, $writer, $runtimeMs): ImportRunOutcome {
                    $this->applyResult($fresh, $summary, $writer, $runtimeMs);
                    $this->telemetry->evaluated($fresh);

                    return ImportRunOutcome::fromEvaluatedImport($fresh);
                },
            );
            $this->telemetry->finishSpan();
            $status = $outcome instanceof ImportRunOutcome ? $outcome->status->value : ImportRunStatus::Superseded->value;
            if ($outcome instanceof ImportRunOutcome) {
                $this->refreshShortNames($import, $summary);
            }
        } catch (ImportRunSupersededException) {
            $status = ImportRunStatus::Superseded->value;
            $this->importLogger->info('import.run.superseded_during_processing', [
                'id' => $context->importId,
                'run_id' => $context->runId->toRfc4122(),
            ]);
            $this->entityManager()->clear();
        } catch (\Throwable $e) {
            $error = $e;
            $status = ImportRunErrorClassifier::isRetryable($e) ? ImportRunTelemetryInterface::STATUS_RETRYING : ImportRunStatus::Failed->value;
            $this->handleRunError($context, $e, $this->runtimeSince($started));
        } finally {
            $this->telemetry->end($status, $error);
            $this->commitGuard->deactivate();
            $this->auditContext->popSuppressedEntityAudit();
        }
    }

    private function handleRunError(ImportRunContext $context, \Throwable $e, int $runtimeMs): void
    {
        $logContext = [
            'id' => $context->importId,
            'run_id' => $context->runId->toRfc4122(),
            'ex' => $e::class,
            'msg' => $e->getMessage(),
        ];

        if (ImportRunErrorClassifier::isRetryable($e)) {
            $this->importLogger->warning('import.run.retryable_error', $logContext);

            throw $e;
        }

        $this->importLogger->critical('import.failed', $logContext);

        $this->runLifecycle->fail(
            $context,
            ImportRunErrorClassifier::reasonCodeFor($e),
            static function (Import $import) use ($runtimeMs): void {
                $import->markAsFailed($runtimeMs);
            },
        );
    }

    /** New short names go to the list after the run, so a failure there cannot fail the import (#2647). */
    private function refreshShortNames(Import $import, ImportSummary $summary): void
    {
        $hospitalId = $import->getHospital()?->getId();
        $report = $summary->shortNameReport;
        if (null !== $hospitalId && $report instanceof ImportShortNameReport && [] !== $report->unknownNameRows) {
            $this->bus->dispatch(new RefreshHospitalShortNamesMessage($hospitalId));
        }
    }

    /** The short names are read once per run, so names assigned during the run apply from the next run (#2647). */
    private function shortNameRowCheck(Import $import): ShortNameRowCheck
    {
        return $this->shortNameRowCheckFactory->forHospital((int) $import->getHospital()?->getId());
    }

    /**
     * Applies reject file, deduplication and evaluation to the freshly loaded import.
     */
    private function applyResult(Import $fresh, ImportSummary $summary, RejectWriterInterface $writer, int $runtimeMs): ImportSummary
    {
        $absRejectPath = $writer->getPath();
        if ($summary->rejected > 0 && \is_string($absRejectPath) && '' !== $absRejectPath) {
            $fresh->setRejectFilePath($this->fileStorage->toRelative($absRejectPath));
        }

        $fresh->applyShortNameReport($summary->shortNameReport);

        // Before deduplication, so rows replaced by later imports still count for this file.
        $this->exportPeriodDeriver->apply($fresh);
        $this->dataCoverageCalculator->apply($fresh);

        // A failing file must not replace rows of other imports. Deduplication keeps total and rejected, so it cannot
        // change this decision.
        if (!ImportEvaluation::fails($summary)) {
            $this->telemetry->startSpan('import.deduplicate');
            $dedupResult = $this->deduplicationService->deduplicateForImport($fresh);
            $this->telemetry->finishSpan();
            $this->deduplicationService->applyDeduplicationStats($fresh, $dedupResult);
            $summary = $this->deduplicationService->adjustSummary($summary, $dedupResult);
        }

        ImportEvaluation::apply($fresh, $summary, $runtimeMs);

        return $summary;
    }

    /**
     * Behaviour for messages queued before import runs existed. Remove once no legacy messages remain.
     */
    private function processLegacyMessage(int $importId): void
    {
        $import = $this->importRepository->findOneBy(['id' => $importId]);
        if (!$import instanceof Import) {
            $this->importLogger->error('import.not_found', ['id' => $importId]);

            return;
        }

        $source = $this->resolveSourceFile($import, null);
        if ($source instanceof ImportRunReasonCode) {
            $reason = $source->describe();
            $this->markFailed($import, $reason);
            $this->dispatchImportOutcome($importId, $reason);

            return;
        }

        // #1005 / #2337: the same structure check as a run, before the rows of an earlier run are removed. It also
        // puts the format profile on the import (#1993), which markAsRunning() below writes when the file passes.
        if ($this->structureGuard->failUnsupportedWithoutRun($source, ImportType::ALLOCATION, $import)) {
            $reason = ImportRunReasonCode::FormatUnsupported->describe();
            $this->markFailed($import, $reason);
            $this->dispatchImportOutcome($importId, $reason);

            return;
        }

        $filePath = $source;

        $this->auditContext->pushSuppressedEntityAudit(ImportRunSuppressedAuditClasses::fqcnList());
        try {
            if ($import->hasRunBefore()) {
                $this->cleanupPreviousRun($import);
            }

            $import->markAsRunning();
            $this->flushWithImportIntent('import.run.started', $import);

            $reader = $this->rowReaderFactory->createFromCsvFile($filePath);
            $writer = $this->rejectWriterFactory->create();
            $writer->start($import);

            try {
                $this->run($import, $reader, $writer);
            } catch (\Throwable $e) {
                $this->importLogger->critical('import.failed', [
                    'id' => $import->getId(),
                    'ex' => $e::class,
                    'msg' => $e->getMessage(),
                ]);
                $this->dispatchImportOutcome($importId, $e->getMessage());

                return;
            }

            $this->dispatchImportOutcome($importId);
        } finally {
            $this->auditContext->popSuppressedEntityAudit();
        }
    }

    /**
     * @return string|ImportRunReasonCode the resolved absolute path, or why the run cannot start
     */
    private function resolveSourceFile(Import $import, ?Uuid $runId): string|ImportRunReasonCode
    {
        $permissionFailure = $this->runPermissionCheck->failureForRun($import, $runId);
        if ($permissionFailure instanceof ImportRunReasonCode) {
            return $permissionFailure;
        }

        $filePath = $import->getFilePath();
        if (null === $filePath) {
            return ImportRunReasonCode::MissingFilePath;
        }

        try {
            $filePath = $this->fileStorage->resolve($filePath);
        } catch (ImportFilePathOutsideBaseException $e) {
            $this->importLogger->error('import.file_path.outside_base', [
                'id' => $import->getId(),
                'msg' => $e->getMessage(),
            ]);

            return ImportRunReasonCode::InvalidFilePath;
        }

        return \is_file($filePath) ? $filePath : ImportRunReasonCode::FileNotFound;
    }

    private function markFailed(Import $import, string $reason): void
    {
        $import->setStatus(ImportStatus::FAILED);
        $this->flushWithImportIntent(AuditEntry::INTENT_IMPORT_RUN_FAILED, $import, ['reason' => $reason]);

        $this->importLogger->error('import.failed.precondition', [
            'id' => $import->getId(),
            'reason' => $reason,
        ]);
    }

    private function dispatchImportOutcome(int $importId, ?string $failureReason = null): void
    {
        $this->entityManager();

        /** @var ImportRepository $importRepository */
        $importRepository = $this->managerRegistry->getRepository(Import::class);
        $import = $importRepository->find($importId);
        if (!$import instanceof Import) {
            return;
        }

        $status = $import->getStatus();
        if (ImportStatus::FAILED === $status) {
            $this->dispatcher->dispatch(new ImportFailed(
                $importId,
                $failureReason ?? $this->resolveFailureReason($import),
            ));

            return;
        }

        if ($status?->isFinal() ?? false) {
            $this->dispatcher->dispatch(new ImportCompleted($importId));
        }
    }

    private function resolveFailureReason(Import $import): string
    {
        $rowCount = $import->getRowCount() ?? 0;
        if (0 === $rowCount) {
            return 'Import file contained no rows.';
        }

        $rejected = $import->getRowsRejected() ?? 0;
        if ($rejected > 0) {
            return sprintf(
                'Import exceeded the maximum allowed rejection ratio (%d of %d rows rejected).',
                $rejected,
                $rowCount,
            );
        }

        return 'Import processing failed.';
    }

    /** @param array<string, mixed> $metadata */
    private function flushWithImportIntent(string $intent, Import $import, array $metadata = []): void
    {
        $em = $this->entityManager();

        $meta = array_merge(['import_id' => $import->getId()], $metadata);
        $this->auditContext->beginIntent($intent, $meta);
        try {
            $this->commitGuard->flush($em);
        } finally {
            $this->auditContext->endIntent();
        }
    }

    private function entityManager(): EntityManagerInterface
    {
        if (!$this->em->isOpen()) {
            $this->managerRegistry->resetManager();
        }

        $em = $this->managerRegistry->getManager();
        if (!$em instanceof EntityManagerInterface) {
            throw new \LogicException('Expected Doctrine ORM EntityManager.');
        }

        return $em;
    }

    private function cleanupPreviousRun(Import $import): void
    {
        $this->previousRunCleanupService->cleanup($import);
    }

    private function runtimeSince(int $started): int
    {
        return $this->durations->elapsedMilliseconds($started);
    }
}
