<?php

declare(strict_types=1);

namespace App\Tests\Import\Integration\MessageHandler;

use App\Import\Domain\Enum\ImportStatus;

/**
 * #578: from the file to the projection, only accepted rows count as caseload. Rejected rows and duplicates
 * never reach the statistics, the valid rows of a partial import do.
 */
final class ImportAllocationsMessageHandlerCaseloadIntegrityTest extends ImportAllocationsMessageHandlerTestCase
{
    public function testAPartialImportCountsItsValidRowsOnceAndNoRejectedRow(): void
    {
        ['id' => $sourceId, 'csvPath' => $csvPath] = $this->arrangeSingleRowSuccessfulCsvImport();
        // 8 rows: 6 distinct valid cases, 1 exact copy of the first one, 1 with an unreadable date.
        // 1 of 8 rejected = 12.5 %: partial (5 % to < 35 %), so the import stays in the statistics.
        $id = $this->arrangeImportOfSameHospital($sourceId, $this->partialCsv($csvPath));

        $this->processInNewRun($id);

        $this->em->clear();
        $import = $this->imports->find($id);
        self::assertNotNull($import);
        self::assertSame(ImportStatus::PARTIAL, $import->getStatus());
        self::assertSame(8, $import->getRowCount());
        self::assertSame(1, $import->getRowsRejected());
        self::assertSame(1, $import->getRowsDeduplicatedDiscarded());
        // 8 rows − 1 rejected − 1 duplicate = 6 cases.
        self::assertSame(6, $import->getRowsPassed());
        self::assertSame(6, $this->countAllocationsForImport($id));
        self::assertSame(6, $this->countProjectionRowsForImport($id));
        self::assertSame(1, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM import_reject WHERE import_id = ?', [$id]));
    }

    private function partialCsv(string $csvPath): string
    {
        $lines = preg_split('/\r\n|\n/', rtrim((string) file_get_contents($csvPath))) ?: [];
        $header = (string) $lines[0];
        $row = (string) end($lines);

        // Same case on six different minutes: 10:19 is both the allocation and the creation time.
        $valid = array_map(static fn (int $minute): string => str_replace('10:19', \sprintf('10:%02d', $minute), $row), range(19, 24));

        return implode("\n", [
            $header,
            ...$valid,
            $valid[0],
            str_replace('07.01.2025', 'not-a-date', $row),
        ])."\n";
    }
}
