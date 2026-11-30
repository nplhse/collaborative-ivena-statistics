<?php

declare(strict_types=1);

namespace App\Tests\Import\Integration\Application\MessageHandler;

use App\Import\Application\Message\ImportAllocationsMessage;
use App\Import\Domain\Enum\ImportStatus;

/**
 * #1005: a file the importer does not understand ends the run before any row is mapped, keeps the rows of the
 * earlier run and reports the facts as one reject.
 */
final class ImportAllocationsMessageHandlerFormatTest extends ImportAllocationsMessageHandlerTestCase
{
    public function testAnUnsupportedLayoutFailsBeforeTheRowsOfTheEarlierRunAreRemoved(): void
    {
        // An earlier run imported the single row; then the file is replaced by the same row without the department.
        ['id' => $id, 'csvPath' => $csvPath] = $this->arrangeSingleRowSuccessfulCsvImport();
        $this->handler()->__invoke(new ImportAllocationsMessage($id));
        file_put_contents($csvPath, $this->singleRowCsv(['Fachbereich' => null]));

        $this->processInNewRun($id);

        $this->em->clear();
        self::assertSame(ImportStatus::FAILED, $this->imports->find($id)?->getStatus());
        self::assertSame(1, $this->countAllocationsForImport($id), 'the rows of the earlier run stay');
        $connection = $this->em->getConnection();
        self::assertSame('format_unsupported', $connection->fetchOne(
            'SELECT reason_code FROM import_run WHERE import_id = :id ORDER BY created_at DESC, id DESC LIMIT 1',
            ['id' => $id],
        ));
        $messages = $connection->fetchFirstColumn('SELECT messages FROM import_reject WHERE import_id = :id', ['id' => $id]);
        self::assertCount(1, $messages);
        self::assertStringContainsString('FORMAT_UNSUPPORTED | Unsupported file layout | missing columns: fachbereich', (string) $messages[0]);
    }
}
