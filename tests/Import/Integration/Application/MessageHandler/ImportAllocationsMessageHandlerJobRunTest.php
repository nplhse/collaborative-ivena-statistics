<?php

declare(strict_types=1);

namespace App\Tests\Import\Integration\Application\MessageHandler;

use App\Import\Application\Message\ImportAllocationsMessage;
use App\Import\Application\Service\ImportRunLifecycle;
use App\Import\Domain\Enum\ImportRunTrigger;

/**
 * Every attempt of an allocation import run is recorded in job_run (ADR 018), and its counters match the import.
 */
final class ImportAllocationsMessageHandlerJobRunTest extends ImportAllocationsMessageHandlerTestCase
{
    public function testAFinishedRunIsRecordedWithTheCountersOfTheImport(): void
    {
        // The sample file: 5 rows, the row with age 100 is rejected. 1 of 5 = 20 % rejected, so the run is partial.
        ['id' => $id] = $this->arrangeAllocationImportSampleCsvImport();
        $run = self::getContainer()->get(ImportRunLifecycle::class)->register($id, ImportRunTrigger::Console);

        $this->handler()->__invoke(new ImportAllocationsMessage($id, $run->getId()->toRfc4122()));

        $jobRun = $this->onlyJobRun($id);
        self::assertSame('allocation_import', $jobRun['job']);
        self::assertSame('console', $jobRun['triggered_by']);
        self::assertSame('partial', $jobRun['status']);
        self::assertSame('partial', $this->em->getConnection()->fetchOne('SELECT status FROM import_run WHERE id = ?', [$run->getId()->toRfc4122()]));
        self::assertSame(1, (int) $jobRun['attempt']);
        self::assertSame($run->getId()->toRfc4122(), $jobRun['import_run_id']);
        self::assertNotNull($jobRun['finished_at']);
        self::assertGreaterThan(0, (int) $jobRun['peak_memory_bytes']);
        self::assertNull($jobRun['error_class']);
        $import = $this->em->getConnection()->fetchAssociative(
            'SELECT hospital_id, row_count, rows_passed, rows_rejected, rows_deduplicated FROM import WHERE id = ?',
            [$id],
        );
        self::assertIsArray($import);
        self::assertSame((int) $import['hospital_id'], (int) $jobRun['hospital_id']);
        self::assertSame([5, 4, 1, 0], [(int) $import['row_count'], (int) $import['rows_passed'], (int) $import['rows_rejected'], (int) $import['rows_deduplicated']]);
        $metrics = $this->metrics($jobRun);
        self::assertSame(5, $metrics['rows_total']);
        self::assertSame(4, $metrics['rows_ok']);
        self::assertSame(1, $metrics['rows_rejected']);
        self::assertSame(0, $metrics['rows_deduplicated']);
        self::assertGreaterThanOrEqual(1, $metrics['chunks'], 'The final flush of the importer is a chunk.');
        self::assertIsInt($metrics['read_ms']);
        self::assertGreaterThanOrEqual(0, $metrics['read_ms']);
        self::assertIsInt($metrics['map_ms']);
        self::assertGreaterThanOrEqual(0, $metrics['map_ms']);
        self::assertIsInt($metrics['persist_ms']);
        self::assertGreaterThanOrEqual(0, $metrics['persist_ms']);
    }

    public function testAMissingFileIsRecordedAsAFailedRun(): void
    {
        ['id' => $id, 'csvPath' => $csvPath] = $this->arrangeSingleRowSuccessfulCsvImport();
        \unlink($csvPath);
        $run = self::getContainer()->get(ImportRunLifecycle::class)->register($id, ImportRunTrigger::Console);

        $this->handler()->__invoke(new ImportAllocationsMessage($id, $run->getId()->toRfc4122()));

        $jobRun = $this->onlyJobRun($id);
        self::assertSame('failed', $jobRun['status']);
        self::assertNotNull($jobRun['finished_at']);
        self::assertArrayNotHasKey('rows_total', $this->metrics($jobRun));
    }

    /**
     * @return array<string, mixed>
     */
    private function onlyJobRun(int $importId): array
    {
        $rows = $this->em->getConnection()->fetchAllAssociative("SELECT * FROM job_run WHERE job = 'allocation_import' AND import_id = ?", [$importId]);
        self::assertCount(1, $rows);

        return $rows[0];
    }

    /**
     * @param array<string, mixed> $jobRun
     *
     * @return array<string, mixed>
     */
    private function metrics(array $jobRun): array
    {
        $metrics = json_decode((string) $jobRun['metrics'], true);
        self::assertIsArray($metrics);

        return $metrics;
    }
}
