<?php

declare(strict_types=1);

namespace App\Import\Application\Service;

use App\Import\Application\DTO\ImportRequeueBatchOptions;
use App\Import\Application\DTO\ImportRequeueBatchSummary;
use App\Import\Application\DTO\ImportRequeueItemResult;
use App\Import\Application\Exception\DispatchException;
use App\Import\Application\Exception\ImportCreatorMissingException;
use App\Import\Application\Exception\ImportFilePathOutsideBaseException;
use App\Import\Application\Exception\ImportNotFoundException;
use App\Import\Application\Exception\ImportRequeueInterruptedException;
use App\Import\Application\Exception\ImportTypeMismatchException;
use App\Import\Application\ImportDispatchExitCode;
use App\Import\Domain\Entity\ImportBatchRun;
use App\Import\Domain\Entity\ImportBatchRunItem;
use App\Import\Domain\Enum\ImportBatchRunItemStatus;
use App\Import\Domain\Enum\ImportBatchRunStatus;
use App\Import\Domain\Enum\ImportRunReasonCode;
use App\Import\Domain\Enum\ImportRunTrigger;
use App\Import\Infrastructure\Repository\ImportBatchRunRepository;
use App\Import\Infrastructure\Repository\ImportRepository;
use Psr\Clock\ClockInterface;

final readonly class ImportRequeueBatchOrchestrator
{
    public function __construct(
        private ImportRepository $importRepository,
        private ImportBatchRunRepository $batchRunRepository,
        private ImportAllocationsDispatcher $dispatcher,
        private ImportRequeueResumeResolver $resumeResolver,
        private ImportBatchCompletion $batchCompletion,
        private ImportFileStorage $fileStorage,
        private ClockInterface $clock,
    ) {
    }

    public function run(
        ImportRequeueBatchOptions $options,
        ?ImportRequeueRunControl $runControl = null,
    ): ImportRequeueBatchSummary {
        $imports = $this->importRepository->findIdsForRequeue(
            fromId: $options->fromId,
            onlyId: $options->onlyId,
            onlyIds: $options->onlyIds,
            limit: $options->limit,
        );

        if ($options->dryRun) {
            return $this->runDry($imports);
        }

        $run = $this->resolveRun($options);
        $slice = $this->resumeResolver->resolveSlice($imports, $run, $options->maxRetriesPerImport);
        $lastItem = $run instanceof ImportBatchRun ? $run->getLastItem() : null;

        if ([] === $slice && $run instanceof ImportBatchRun && $lastItem instanceof ImportBatchRunItem && ($lastItem->getAttemptCount() >= $options->maxRetriesPerImport && \in_array($lastItem->getStatus(), [
            ImportBatchRunItemStatus::DispatchFailed,
            ImportBatchRunItemStatus::Interrupted,
            ImportBatchRunItemStatus::Running,
        ], true))) {
            $lastItem->markSkipped(sprintf(
                'Max retries (%d) exceeded for import #%d',
                $options->maxRetriesPerImport,
                $lastItem->getImportId(),
            ));
            $run->setStatus(ImportBatchRunStatus::Failed);
            $run->setFinishedAt($this->clock->now());
            $this->batchRunRepository->flush();

            return new ImportRequeueBatchSummary(
                exitCode: ImportDispatchExitCode::CRITICAL,
                skipped: 1,
                runId: $run->getId(),
                maxRetriesExceeded: true,
            );
        }

        if (!$run instanceof ImportBatchRun) {
            $run = new ImportBatchRun($options->toArray());
            $this->batchRunRepository->save($run);
            $this->batchRunRepository->flush();
        }

        $dispatched = 0;
        $failed = 0;
        $skipped = 0;
        $results = [];

        try {
            foreach ($slice as $import) {
                $runControl?->throwIfStopRequested();

                $item = $this->resolveItemForImport($run, $import);
                // A run that would fail before reading a row is not queued, so the import keeps its status (#2545).
                $failure = $this->predictableFailure($import);
                if ($failure instanceof ImportRunReasonCode) {
                    $item->markSkipped($failure->describe());
                    $run->addItem($item);
                    $this->batchRunRepository->save($run);
                    $this->batchRunRepository->flush();
                    ++$skipped;
                    $results[] = new ImportRequeueItemResult(
                        $import['id'],
                        $import['name'],
                        $import['filePath'],
                        'skipped: '.$failure->value,
                    );

                    continue;
                }

                $item->markRunning();
                $run->addItem($item);
                $this->batchRunRepository->save($run);
                $this->batchRunRepository->flush();

                try {
                    // Registering the run marks the item as queued in the same transaction; from then on only
                    // the run updates it, even if a fast worker already finished it.
                    $this->dispatcher->dispatch($import['id'], ImportRunTrigger::BatchRequeue, $options->initiatedByUserId, $item);
                    ++$dispatched;
                    $results[] = new ImportRequeueItemResult(
                        $import['id'],
                        $import['name'],
                        $import['filePath'],
                        'dispatched',
                    );
                } catch (ImportNotFoundException|ImportCreatorMissingException|ImportTypeMismatchException|DispatchException $e) {
                    $item->markDispatchFailed($e->getMessage());
                    ++$failed;
                    $results[] = new ImportRequeueItemResult(
                        $import['id'],
                        $import['name'],
                        $import['filePath'],
                        'failed',
                    );
                }

                $this->batchRunRepository->flush();
                // A stop request takes effect between items, so a dispatched item is never marked as interrupted.
                $runControl?->throwIfStopRequested();
            }

            $run->closeDispatch($this->clock->now());
            $this->batchRunRepository->flush();
            // Items may all have finished during the dispatch phase; then nobody else completes the batch.
            $this->batchCompletion->complete((int) $run->getId());

            $exitCode = $failed > 0 ? ImportDispatchExitCode::FAILURE : ImportDispatchExitCode::SUCCESS;

            return new ImportRequeueBatchSummary(
                exitCode: $exitCode,
                dispatched: $dispatched,
                failed: $failed,
                skipped: $skipped,
                runId: $run->getId(),
                results: $results,
            );
        } catch (ImportRequeueInterruptedException) {
            $run->setStatus(ImportBatchRunStatus::Interrupted);
            $run->setFinishedAt($this->clock->now());
            $this->batchRunRepository->flush();

            return new ImportRequeueBatchSummary(
                exitCode: ImportDispatchExitCode::CRITICAL,
                dispatched: $dispatched,
                failed: $failed,
                skipped: $skipped,
                runId: $run->getId(),
                interrupted: true,
                results: $results,
            );
        }
    }

    /**
     * @param list<array{id: int, name: ?string, filePath: ?string, hospitalId: ?int}> $imports
     */
    private function runDry(array $imports): ImportRequeueBatchSummary
    {
        $results = [];
        $wouldDispatch = 0;
        $skipped = 0;
        foreach ($imports as $import) {
            $failure = $this->predictableFailure($import);
            if ($failure instanceof ImportRunReasonCode) {
                ++$skipped;
            } else {
                ++$wouldDispatch;
            }

            $results[] = new ImportRequeueItemResult(
                $import['id'],
                $import['name'],
                $import['filePath'],
                $failure instanceof ImportRunReasonCode ? 'would_skip: '.$failure->value : 'would_dispatch',
            );
        }

        return new ImportRequeueBatchSummary(
            exitCode: ImportDispatchExitCode::SUCCESS,
            skipped: $skipped,
            wouldDispatch: $wouldDispatch,
            results: $results,
        );
    }

    /**
     * Why a run would fail before reading a row, known without queuing it: no hospital, or no usable source file.
     * A console run needs no import permission (#2545); a missing creator still fails when the run is queued.
     *
     * @param array{id: int, name: ?string, filePath: ?string, hospitalId: ?int} $import
     */
    private function predictableFailure(array $import): ?ImportRunReasonCode
    {
        if (null === $import['hospitalId']) {
            return ImportRunReasonCode::MissingHospital;
        }

        if (null === $import['filePath']) {
            return ImportRunReasonCode::MissingFilePath;
        }

        try {
            $path = $this->fileStorage->resolve($import['filePath']);
        } catch (ImportFilePathOutsideBaseException) {
            return ImportRunReasonCode::InvalidFilePath;
        }

        return \is_file($path) ? null : ImportRunReasonCode::FileNotFound;
    }

    private function resolveRun(ImportRequeueBatchOptions $options): ?ImportBatchRun
    {
        if (null !== $options->runId) {
            return $this->batchRunRepository->find($options->runId);
        }

        if ($options->resume) {
            return $this->batchRunRepository->findLatestIncomplete();
        }

        return null;
    }

    /**
     * @param array{id: int, name: ?string, filePath: ?string, hospitalId: ?int} $import
     */
    private function resolveItemForImport(ImportBatchRun $run, array $import): ImportBatchRunItem
    {
        $lastItem = $run->getLastItem();
        if ($lastItem instanceof ImportBatchRunItem
            && $lastItem->getImportId() === $import['id']
            && \in_array($lastItem->getStatus(), [
                ImportBatchRunItemStatus::Running,
                ImportBatchRunItemStatus::DispatchFailed,
                ImportBatchRunItemStatus::Interrupted,
            ], true)) {
            return $lastItem;
        }

        return new ImportBatchRunItem($import['id'], $import['name']);
    }
}
