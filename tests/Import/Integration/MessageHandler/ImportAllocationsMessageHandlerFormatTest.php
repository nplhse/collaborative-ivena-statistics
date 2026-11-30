<?php

declare(strict_types=1);

namespace App\Tests\Import\Integration\MessageHandler;

use App\Import\Application\Message\ImportAllocationsMessage;
use App\Import\Domain\Enum\ImportStatus;
use Doctrine\DBAL\Connection;

/**
 * #1005: a file the importer does not understand ends the run before any row is mapped, keeps the rows of the
 * earlier run and reports the facts as one reject.
 */
final class ImportAllocationsMessageHandlerFormatTest extends ImportAllocationsMessageHandlerTestCase
{
    public function testAnUnsupportedLayoutFailsBeforeTheRowsOfTheEarlierRunAreRemoved(): void
    {
        ['id' => $id, 'csvPath' => $csvPath] = $this->arrangeSingleRowSuccessfulCsvImport();

        try {
            $this->handler->__invoke(new ImportAllocationsMessage($id));
            self::assertSame(1, $this->countAllocationsForImport($id));

            // The same file without the department column.
            $lines = explode("\n", (string) file_get_contents($csvPath));
            $header = str_getcsv($lines[0], ';', '"', '');
            $drop = array_search('Fachbereich', $header, true);
            self::assertIsInt($drop);
            $rewritten = array_map(static function (string $line) use ($drop): string {
                if ('' === $line) {
                    return $line;
                }
                $cells = str_getcsv($line, ';', '"', '');
                unset($cells[$drop]);

                return implode(';', array_map(static fn (?string $c): string => '"'.(string) $c.'"', $cells));
            }, $lines);
            file_put_contents($csvPath, implode("\n", $rewritten));

            $this->processInNewRun($id);

            $this->em->clear();
            $import = $this->imports->find($id);
            self::assertNotNull($import);
            self::assertSame(ImportStatus::FAILED, $import->getStatus());
            self::assertSame(1, $this->countAllocationsForImport($id), 'the rows of the earlier run stay');

            $connection = self::getContainer()->get(Connection::class);
            self::assertSame('format_unsupported', $connection->fetchOne(
                'SELECT reason_code FROM import_run WHERE import_id = :id ORDER BY created_at DESC, id DESC LIMIT 1',
                ['id' => $id],
            ));
            $messages = $connection->fetchFirstColumn('SELECT messages FROM import_reject WHERE import_id = :id', ['id' => $id]);
            self::assertCount(1, $messages);
            self::assertStringContainsString('FORMAT_UNSUPPORTED | Unsupported file layout | missing columns: fachbereich', (string) $messages[0]);
        } finally {
            if (is_file($csvPath)) {
                @unlink($csvPath);
            }
        }
    }
}
