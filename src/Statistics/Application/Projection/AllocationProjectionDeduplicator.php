<?php

declare(strict_types=1);

namespace App\Statistics\Application\Projection;

use App\Statistics\Application\Contract\AllocationDuplicateReaderInterface;
use App\Statistics\Application\Contract\AllocationDuplicateWriterInterface;
use App\Statistics\Application\Projection\Dto\DeduplicationReport;
use App\Statistics\Application\Projection\Dto\DeduplicationResult;
use App\Statistics\Application\Projection\Dto\DeduplicationStrategySummary;
use Psr\Log\LoggerInterface;

/**
 * Removes duplicate allocations that inflate allocation_stats_projection counts.
 *
 * Which rows are duplicates, and which row of a group is kept, is decided by AllocationDuplicateReaderInterface
 * (see AllocationDuplicateQuery for the rules): ENR strategy for rows with a case_id_hash, fingerprint strategy for
 * rows without one. This class reports the duplicates, deletes them with their projection rows and assessments in
 * batches inside one transaction, and removes orphan projection rows.
 */
final readonly class AllocationProjectionDeduplicator
{
    public const string PHASE_ANALYZE_ENR = 'analyze_enr';
    public const string PHASE_ANALYZE_FINGERPRINT = 'analyze_fingerprint';
    public const string PHASE_ANALYZE_ORPHANS = 'analyze_orphans';
    public const string PHASE_DELETE_BATCH = 'delete_batch';
    public const string PHASE_DELETE_ORPHANS = 'delete_orphans';

    private const int BATCH_SIZE = 500;
    private const int SAMPLE_LIMIT = 5;

    public function __construct(
        private AllocationDuplicateReaderInterface $reader,
        private AllocationDuplicateWriterInterface $writer,
        private LoggerInterface $logger,
    ) {
    }

    public function analyze(?DeduplicationProgressCallback $progress = null): DeduplicationReport
    {
        return $this->analyzeScoped($progress, null);
    }

    public function analyzeForHospital(int $hospitalId, ?DeduplicationProgressCallback $progress = null): DeduplicationReport
    {
        return $this->analyzeScoped($progress, $hospitalId);
    }

    public function execute(?DeduplicationProgressCallback $progress = null): DeduplicationResult
    {
        return $this->executeScoped($progress, null, null);
    }

    /**
     * @param (\Closure(non-empty-list<int>): void)|null $beforeDelete called with the allocation ids to delete, in the
     *                                                                 deleting transaction before anything is deleted
     */
    public function executeForHospital(
        int $hospitalId,
        int $triggeringImportId,
        ?DeduplicationProgressCallback $progress = null,
        ?\Closure $beforeDelete = null,
    ): DeduplicationResult {
        return $this->executeScoped($progress, $hospitalId, $triggeringImportId, $beforeDelete);
    }

    private function analyzeScoped(?DeduplicationProgressCallback $progress, ?int $hospitalId): DeduplicationReport
    {
        $this->notify($progress, self::PHASE_ANALYZE_ENR, 0, 2, 'Scanning ENR duplicates…');
        $enr = $this->analyzeStrategy(DeduplicationStrategy::Enr, $hospitalId);
        $this->notify(
            $progress,
            self::PHASE_ANALYZE_ENR,
            1,
            2,
            sprintf('Found %d duplicate rows in %d groups', $enr->duplicateRows, $enr->duplicateGroups),
        );
        $this->notify($progress, self::PHASE_ANALYZE_ENR, 2, 2, 'ENR analysis complete');

        $this->notify($progress, self::PHASE_ANALYZE_FINGERPRINT, 0, 2, 'Scanning fingerprint duplicates…');
        $fingerprint = $this->analyzeStrategy(DeduplicationStrategy::Fingerprint, $hospitalId);
        $this->notify(
            $progress,
            self::PHASE_ANALYZE_FINGERPRINT,
            1,
            2,
            sprintf('Found %d duplicate rows in %d groups', $fingerprint->duplicateRows, $fingerprint->duplicateGroups),
        );
        $this->notify($progress, self::PHASE_ANALYZE_FINGERPRINT, 2, 2, 'Fingerprint analysis complete');

        $this->notify($progress, self::PHASE_ANALYZE_ORPHANS, 0, 1, 'Scanning orphan projection rows…');
        $orphanCount = $this->reader->countOrphanProjections();
        $this->notify($progress, self::PHASE_ANALYZE_ORPHANS, 1, 1, sprintf('Found %d orphan projection rows', $orphanCount));

        $report = new DeduplicationReport(
            $enr,
            $fingerprint,
            $orphanCount,
            $this->reader->countEnrHashGroupsSpanningMultipleYears($hospitalId),
        );

        $this->logger->info('projection.deduplicate.analyzed', [
            'hospital_id' => $hospitalId,
            'enr_duplicate_rows' => $enr->duplicateRows,
            'enr_duplicate_groups' => $enr->duplicateGroups,
            'fingerprint_duplicate_rows' => $fingerprint->duplicateRows,
            'fingerprint_duplicate_groups' => $fingerprint->duplicateGroups,
            'orphan_projection_rows' => $orphanCount,
            'enr_hash_groups_spanning_multiple_years' => $report->enrHashGroupsSpanningMultipleYears,
        ]);

        return $report;
    }

    /**
     * @param (\Closure(non-empty-list<int>): void)|null $beforeDelete
     */
    private function executeScoped(
        ?DeduplicationProgressCallback $progress,
        ?int $hospitalId,
        ?int $triggeringImportId,
        ?\Closure $beforeDelete = null,
    ): DeduplicationResult {
        $report = $this->analyzeScoped($progress, $hospitalId);

        $duplicateIds = $this->reader->duplicateAllocationIds($hospitalId);
        $totalDuplicates = \count($duplicateIds);
        $attribution = $this->attributeDuplicateIdsByImport($duplicateIds, $triggeringImportId);

        try {
            [$deletedProjections, $deletedAllocations, $deletedAssessments, $deletedOrphans] = $this->writer->transactional(
                /** @return array{int, int, int, int} */
                function () use ($duplicateIds, $totalDuplicates, $progress, $beforeDelete): array {
                    $deletedProjections = 0;
                    $deletedAllocations = 0;
                    $deletedAssessments = 0;

                    if ($totalDuplicates > 0) {
                        $batchCount = (int) ceil($totalDuplicates / self::BATCH_SIZE);
                        $batchIndex = 0;

                        if ($beforeDelete instanceof \Closure && [] !== $duplicateIds) {
                            $beforeDelete($duplicateIds);
                        }

                        foreach (array_chunk($duplicateIds, self::BATCH_SIZE) as $batch) {
                            ++$batchIndex;
                            $this->notify(
                                $progress,
                                self::PHASE_DELETE_BATCH,
                                $batchIndex,
                                $batchCount,
                                sprintf('Batch %d/%d (projections, allocations, assessments)', $batchIndex, $batchCount),
                            );

                            $assessmentIds = $this->reader->assessmentIdsOfAllocations($batch);
                            $deletedProjections += $this->writer->deleteProjectionRows($batch);
                            $deletedAllocations += $this->writer->deleteAllocations($batch);
                            if ([] !== $assessmentIds) {
                                $deletedAssessments += $this->writer->deleteAssessments($assessmentIds);
                            }
                        }
                    }

                    $this->notify($progress, self::PHASE_DELETE_ORPHANS, 0, 1, 'Removing orphan projection rows…');
                    $deletedOrphans = $this->writer->deleteOrphanProjections();
                    $this->logger->info('projection.deduplicate.orphans_removed', ['rows' => $deletedOrphans]);
                    $this->notify($progress, self::PHASE_DELETE_ORPHANS, 1, 1, sprintf('Removed %d orphan rows', $deletedOrphans));

                    return [$deletedProjections, $deletedAllocations, $deletedAssessments, $deletedOrphans];
                },
            );
        } catch (\Throwable $e) {
            $this->logger->error('projection.deduplicate.failed', [
                'hospital_id' => $hospitalId,
                'triggering_import_id' => $triggeringImportId,
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);

            throw $e;
        }

        $result = new DeduplicationResult(
            $report,
            $deletedProjections,
            $deletedAllocations,
            $deletedAssessments,
            $deletedOrphans,
            $attribution['fromCurrent'],
            $attribution['fromOther'],
        );

        $this->logger->info('projection.deduplicate.deleted', [
            'hospital_id' => $hospitalId,
            'triggering_import_id' => $triggeringImportId,
            'deleted_projections' => $deletedProjections,
            'deleted_allocations' => $deletedAllocations,
            'deleted_assessments' => $deletedAssessments,
            'deleted_orphan_projections' => $deletedOrphans,
            'deleted_from_current_import' => $attribution['fromCurrent'],
            'deleted_from_other_imports' => $attribution['fromOther'],
        ]);

        return $result;
    }

    private function analyzeStrategy(DeduplicationStrategy $strategy, ?int $hospitalId): DeduplicationStrategySummary
    {
        return new DeduplicationStrategySummary(
            $strategy->value,
            $this->reader->countDuplicateGroups($strategy, $hospitalId),
            $this->reader->countDuplicateRows($strategy, $hospitalId),
            $this->reader->sampleDuplicateIds($strategy, $hospitalId, self::SAMPLE_LIMIT),
        );
    }

    /**
     * @param list<int> $duplicateIds
     *
     * @return array{fromCurrent: int, fromOther: int}
     */
    private function attributeDuplicateIdsByImport(array $duplicateIds, ?int $triggeringImportId): array
    {
        if ([] === $duplicateIds || null === $triggeringImportId) {
            return ['fromCurrent' => 0, 'fromOther' => 0];
        }

        $fromCurrent = $this->reader->countAllocationsOfImport($duplicateIds, $triggeringImportId);

        return [
            'fromCurrent' => $fromCurrent,
            'fromOther' => \count($duplicateIds) - $fromCurrent,
        ];
    }

    private function notify(
        ?DeduplicationProgressCallback $progress,
        string $phase,
        int $current,
        int $max,
        string $message,
    ): void {
        $progress?->onProgress($phase, $current, $max, $message);
    }
}
