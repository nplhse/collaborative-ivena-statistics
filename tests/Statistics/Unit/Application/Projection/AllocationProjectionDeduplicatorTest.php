<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\Application\Projection;

use App\Statistics\Application\Contract\AllocationDuplicateReaderInterface;
use App\Statistics\Application\Projection\AllocationProjectionDeduplicator;
use App\Statistics\Application\Projection\DeduplicationStrategy;
use App\Tests\Statistics\Doubles\RecordingAllocationDuplicateWriter;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\ErrorHandler\BufferingLogger;

final class AllocationProjectionDeduplicatorTest extends TestCase
{
    public function testAnalyzeReportsTheCountsOfBothStrategies(): void
    {
        $reader = $this->reader(
            duplicateRows: [DeduplicationStrategy::Enr->value => 3, DeduplicationStrategy::Fingerprint->value => 1],
            duplicateGroups: [DeduplicationStrategy::Enr->value => 2, DeduplicationStrategy::Fingerprint->value => 1],
            samples: [DeduplicationStrategy::Enr->value => [11, 12, 13], DeduplicationStrategy::Fingerprint->value => [21]],
            orphans: 4,
            multiYearGroups: 5,
        );
        $deduplicator = new AllocationProjectionDeduplicator($reader, $this->writer(), new NullLogger());

        $report = $deduplicator->analyze();

        self::assertSame('enr', $report->enr->strategy);
        self::assertSame(2, $report->enr->duplicateGroups);
        self::assertSame(3, $report->enr->duplicateRows);
        self::assertSame([11, 12, 13], $report->enr->sampleAllocationIds);
        self::assertSame('fingerprint', $report->fingerprint->strategy);
        self::assertSame(1, $report->fingerprint->duplicateGroups);
        self::assertSame(1, $report->fingerprint->duplicateRows);
        self::assertSame([21], $report->fingerprint->sampleAllocationIds);
        self::assertSame(4, $report->orphanProjectionRows);
        self::assertSame(5, $report->enrHashGroupsSpanningMultipleYears);
        self::assertSame(4, $report->totalDuplicateRows());
    }

    public function testExecuteDeletesTheDuplicatesInBatchesOf500(): void
    {
        $reader = $this->reader(duplicateIds: range(1, 501));
        $writer = $this->writer();
        $deduplicator = new AllocationProjectionDeduplicator($reader, $writer, new NullLogger());

        $result = $deduplicator->execute();

        self::assertSame([500, 1], array_map(\count(...), $writer->deletedAllocationBatches));
        self::assertSame(501, $result->deletedAllocations);
        self::assertSame(501, $result->deletedProjections);
    }

    public function testExecuteDeletesTheAssessmentsOfTheDeletedAllocations(): void
    {
        $reader = $this->reader(duplicateIds: [7, 8], assessmentIds: [70]);
        $writer = $this->writer();
        $deduplicator = new AllocationProjectionDeduplicator($reader, $writer, new NullLogger());

        $result = $deduplicator->execute();

        self::assertSame([[70]], $writer->deletedAssessmentBatches);
        self::assertSame(1, $result->deletedAssessments);
    }

    public function testExecuteForHospitalHandsTheIdsToTheCallerInsideTheTransactionBeforeDeleting(): void
    {
        $reader = $this->reader(duplicateIds: [7, 8]);
        $writer = $this->writer();
        $deduplicator = new AllocationProjectionDeduplicator($reader, $writer, new NullLogger());

        $deduplicator->executeForHospital(1, 99, beforeDelete: static function (array $ids) use ($writer): void {
            $writer->events[] = 'beforeDelete:'.implode(',', $ids);
        });

        self::assertSame(
            ['begin', 'beforeDelete:7,8', 'deleteProjectionRows', 'deleteAllocations', 'deleteOrphanProjections', 'commit'],
            $writer->events,
        );
    }

    public function testExecuteForHospitalAttributesTheDeletionsToTheTriggeringImport(): void
    {
        $reader = $this->reader(duplicateIds: [7, 8, 9], allocationsOfImport: 1);
        $deduplicator = new AllocationProjectionDeduplicator($reader, $this->writer(), new NullLogger());

        $result = $deduplicator->executeForHospital(1, 99);

        self::assertSame(1, $result->deletedFromCurrentImport);
        self::assertSame(2, $result->deletedFromOtherImports);
    }

    public function testExecuteWithoutTriggeringImportAttributesNothing(): void
    {
        $reader = $this->reader(duplicateIds: [7, 8, 9], allocationsOfImport: 1);
        $deduplicator = new AllocationProjectionDeduplicator($reader, $this->writer(), new NullLogger());

        $result = $deduplicator->execute();

        self::assertSame(0, $result->deletedFromCurrentImport);
        self::assertSame(0, $result->deletedFromOtherImports);
    }

    public function testExecuteWithoutDuplicatesOnlyRemovesOrphanProjectionRows(): void
    {
        $reader = $this->reader(duplicateIds: []);
        $writer = $this->writer(deletedOrphans: 2);
        $deduplicator = new AllocationProjectionDeduplicator($reader, $writer, new NullLogger());
        $called = false;

        $result = $deduplicator->executeForHospital(1, 99, beforeDelete: static function () use (&$called): void {
            $called = true;
        });

        self::assertSame(['begin', 'deleteOrphanProjections', 'commit'], $writer->events);
        self::assertFalse($called);
        self::assertSame(2, $result->deletedOrphanProjections);
        self::assertSame(2, $result->totalDeletedRows());
    }

    public function testExecuteRollsBackLogsAndRethrowsWhenADeleteFails(): void
    {
        $reader = $this->reader(duplicateIds: [7]);
        $writer = $this->writer(failOnDeleteAllocations: true);
        $logger = new BufferingLogger();
        $deduplicator = new AllocationProjectionDeduplicator($reader, $writer, $logger);

        try {
            $deduplicator->executeForHospital(1, 99);
            self::fail('The failure was not rethrown.');
        } catch (\RuntimeException $e) {
            self::assertSame('delete failed', $e->getMessage());
        }

        self::assertSame(['begin', 'deleteProjectionRows', 'deleteAllocations', 'rollBack'], $writer->events);
        self::assertContains('projection.deduplicate.failed', array_column($logger->cleanLogs(), 1));
    }

    /**
     * @param array<string, int>       $duplicateRows
     * @param array<string, int>       $duplicateGroups
     * @param array<string, list<int>> $samples
     * @param list<int>                $duplicateIds
     * @param list<int>                $assessmentIds
     */
    private function reader(
        array $duplicateRows = [],
        array $duplicateGroups = [],
        array $samples = [],
        array $duplicateIds = [],
        array $assessmentIds = [],
        int $allocationsOfImport = 0,
        int $orphans = 0,
        int $multiYearGroups = 0,
    ): AllocationDuplicateReaderInterface {
        $reader = $this->createStub(AllocationDuplicateReaderInterface::class);
        $reader->method('countDuplicateRows')->willReturnCallback(static fn (DeduplicationStrategy $s): int => $duplicateRows[$s->value] ?? 0);
        $reader->method('countDuplicateGroups')->willReturnCallback(static fn (DeduplicationStrategy $s): int => $duplicateGroups[$s->value] ?? 0);
        $reader->method('sampleDuplicateIds')->willReturnCallback(static fn (DeduplicationStrategy $s): array => $samples[$s->value] ?? []);
        $reader->method('duplicateAllocationIds')->willReturn($duplicateIds);
        $reader->method('assessmentIdsOfAllocations')->willReturn($assessmentIds);
        $reader->method('countAllocationsOfImport')->willReturn($allocationsOfImport);
        $reader->method('countOrphanProjections')->willReturn($orphans);
        $reader->method('countEnrHashGroupsSpanningMultipleYears')->willReturn($multiYearGroups);

        return $reader;
    }

    private function writer(int $deletedOrphans = 0, bool $failOnDeleteAllocations = false): RecordingAllocationDuplicateWriter
    {
        return new RecordingAllocationDuplicateWriter($deletedOrphans, $failOnDeleteAllocations);
    }
}
