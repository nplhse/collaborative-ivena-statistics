<?php

declare(strict_types=1);

namespace App\Import\Application\Service;

use App\Import\Application\Contracts\AllocationImporterInterface;
use App\Import\Application\Contracts\AllocationPersisterInterface;
use App\Import\Application\Contracts\RejectWriterInterface;
use App\Import\Application\Contracts\RowReaderInterface;
use App\Import\Application\Contracts\RowTypeDetectorInterface;
use App\Import\Application\DTO\ImportSummary;
use App\Import\Application\Exception\ImportRunSupersededException;
use App\Import\Application\Exception\RowRejectException;
use App\Import\Application\ShortName\ShortNameRowCheck;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\Enum\AllocationRowType;
use App\Import\Domain\ValueObject\ImportShortNameReport;
use Psr\Log\LoggerInterface;

final readonly class AllocationImporter implements AllocationImporterInterface
{
    public function __construct(
        private RowReaderInterface $reader,
        private RowTypeDetectorInterface $rowTypeDetector,
        private AllocationRowProcessorRegistry $processorRegistry,
        private AllocationPersisterInterface $persister,
        private RejectWriterInterface $rejectWriter,
        private LoggerInterface $logger,
        private ShortNameRowCheck $shortNames,
    ) {
    }

    #[\Override]
    public function import(Import $import): ImportSummary
    {
        $this->processorRegistry->warmAll();
        // Detach Import→Hospital→DispatchArea so native lazy objects cannot flush catalog rows as NULL.
        // Ghosts are also marked read-only; createdBy is captured from this Import, never from the ghost.
        $this->persister->clear();

        $total = $ok = $rejected = 0;
        $rejectReasons = [];

        try {
            $lineNo = 1;

            foreach ($this->reader->rowsAssoc() as $row) {
                ++$lineNo;
                // #2647: a row of another hospital is not imported and not counted; the report names the hospital.
                if (null !== $this->shortNames->otherHospitalOf($row)) {
                    continue;
                }
                ++$total;

                try {
                    $type = $this->rowTypeDetector->detect($row);
                    if (!$type instanceof AllocationRowType) {
                        $messages = ['Unable to detect a supported row type.'];
                        $this->rejectWriter->write($row, $messages, $lineNo);
                        ++$rejected;
                        $rejectReasons[RowRejectException::REASON_ROW_TYPE_UNKNOWN] = ($rejectReasons[RowRejectException::REASON_ROW_TYPE_UNKNOWN] ?? 0) + 1;

                        $this->logger->warning('reject.row_type_unknown', [
                            'line' => $lineNo,
                            'messages' => $messages,
                        ]);

                        continue;
                    }

                    $processor = $this->processorRegistry->get($type);
                    $processor->process($row, $import, $lineNo);
                    ++$ok;
                } catch (RowRejectException $e) {
                    $messages = $e->messages();
                    $this->rejectWriter->write($row, $messages, $lineNo);
                    ++$rejected;
                    $rejectReasons[$e->reasonCategory()] = ($rejectReasons[$e->reasonCategory()] ?? 0) + 1;

                    $this->logger->warning('reject.row_rejected', array_merge([
                        'line' => $lineNo,
                        'messages' => $messages,
                    ], $e->context()));

                    continue;
                }
            }

            $this->persister->flush();
            $this->rejectWriter->close();

            $this->logger->info('import.summary', ['total' => $total, 'ok' => $ok, 'rejected' => $rejected]);

            $report = $this->shortNames->report();
            $this->logShortNameFindings($import, $report);

            return new ImportSummary($total, $ok, $rejected, $rejectReasons, $report);
        } catch (ImportRunSupersededException $e) {
            // A newer run owns the import now: drop the pending chunk and commit nothing more.
            $this->persister->clear();
            $this->closeRejectWriterAfterError();

            throw $e;
        } catch (\Throwable $e) {
            $this->logger->critical('import.abort.unexpected', [
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);

            try {
                $this->persister->flush();
            } catch (\Throwable $flushError) {
                $this->logger->critical('import.abort.flush_failed', [
                    'exception' => $flushError::class,
                    'message' => $flushError->getMessage(),
                ]);
            }

            $this->closeRejectWriterAfterError();

            throw $e;
        }
    }

    /**
     * One warning per run whose file holds rows of other hospitals or unknown short names (#2647): ids and counts only,
     * no hospital names and no short names, so it can go to Sentry.
     */
    private function logShortNameFindings(Import $import, ImportShortNameReport $report): void
    {
        if ($report->isEmpty()) {
            return;
        }

        $this->logger->warning('import.allocation.other_hospital_rows', [
            'id' => $import->getId(),
            'hospital_id' => $import->getHospital()?->getId(),
            // "hospital id:rows" pairs as one string, so the log attribute stays a scalar.
            'other_hospitals' => implode(',', array_map(
                static fn (int $hospitalId, int $rows): string => $hospitalId.':'.$rows,
                array_keys($report->otherHospitalRows),
                $report->otherHospitalRows,
            )),
            'other_hospital_records' => $report->otherHospitalRowCount(),
            'unknown_names' => \count($report->unknownNameRows),
            'unknown_name_records' => $report->unknownNameRowCount(),
        ]);
    }

    /**
     * Closing can fail as well (e.g. the entity manager was closed by a database error).
     * That must not hide the original error, which decides whether the run is retried.
     */
    private function closeRejectWriterAfterError(): void
    {
        try {
            $this->rejectWriter->close();
        } catch (ImportRunSupersededException) {
            // Expected after the run was superseded; the pending rejects are discarded.
        } catch (\Throwable $closeError) {
            $this->logger->critical('import.abort.reject_close_failed', [
                'exception' => $closeError::class,
                'message' => $closeError->getMessage(),
            ]);
        }
    }
}
