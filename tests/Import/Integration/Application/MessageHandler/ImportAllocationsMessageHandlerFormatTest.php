<?php

declare(strict_types=1);

namespace App\Tests\Import\Integration\Application\MessageHandler;

use App\Import\Application\Message\ImportAllocationsMessage;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\Enum\ImportStatus;
use App\Import\Domain\ValueObject\ImportFileFormatProfile;

/**
 * #1005: a file the importer does not understand ends the run before any row is mapped, keeps the rows of the
 * earlier run and reports the facts as one reject. #1993: every run that reads the file stores its format profile.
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

    public function testALegacyMessageWithAnUnsupportedLayoutFailsBeforeTheRowsOfTheEarlierRunAreRemoved(): void
    {
        // #2337: a message without a run goes through the same structure check as a run.
        ['id' => $id, 'csvPath' => $csvPath] = $this->arrangeSingleRowSuccessfulCsvImport();
        $this->handler()->__invoke(new ImportAllocationsMessage($id));
        file_put_contents($csvPath, $this->singleRowCsv(['Fachbereich' => null]));

        $this->handler()->__invoke(new ImportAllocationsMessage($id));

        $this->em->clear();
        $import = $this->imports->find($id);
        self::assertInstanceOf(Import::class, $import);
        self::assertSame(ImportStatus::FAILED, $import->getStatus());
        self::assertSame(1, $this->countAllocationsForImport($id), 'the rows of the earlier run stay');
        self::assertSame(26, $import->getFormatProfile()?->headerColumns, 'the profile describes the file that failed');
        $messages = $this->em->getConnection()->fetchFirstColumn('SELECT messages FROM import_reject WHERE import_id = :id', ['id' => $id]);
        self::assertCount(1, $messages);
        self::assertStringContainsString('FORMAT_UNSUPPORTED | Unsupported file layout | missing columns: fachbereich', (string) $messages[0]);
    }

    public function testALegacyMessageStoresTheFormatProfile(): void
    {
        ['id' => $id] = $this->arrangeSingleRowSuccessfulCsvImport();

        $this->handler()->__invoke(new ImportAllocationsMessage($id));

        self::assertSame(ImportStatus::COMPLETED, $this->imports->find($id)?->getStatus());
        self::assertSame(27, $this->storedProfile($id)->headerColumns);
    }

    public function testEveryRunStoresTheFormatProfileOfTheFileItRead(): void
    {
        // One row with 27 columns; cells with spaces are quoted. Four columns are not read by the import, all of
        // them known IVENA columns (#2331).
        ['id' => $id, 'csvPath' => $csvPath] = $this->arrangeSingleRowSuccessfulCsvImport();

        $this->processInNewRun($id);

        $profile = $this->storedProfile($id);
        self::assertSame([1, 27, ImportFileFormatProfile::LINE_ENDING_LF, ImportFileFormatProfile::QUOTING_PARTIAL], [$profile->records, $profile->headerColumns, $profile->lineEnding(), $profile->quoting()]);
        self::assertSame([], $profile->unknownColumns, 'krankenhaus, khs_versorgungsgebiet, datum and uhrzeit are known IVENA columns the importer leaves out.');

        // A reprocess of the same import reads the file again and replaces the profile.
        file_put_contents($csvPath, str_replace("\n", "\r\n", $this->singleRowCsv()));
        $this->processInNewRun($id);

        self::assertSame(ImportFileFormatProfile::LINE_ENDING_CRLF, $this->storedProfile($id)->lineEnding());
    }

    /**
     * #2338: a file that ends its lines with CR only was read as one line and failed; it now imports its row, and the
     * profile still reports CR.
     */
    public function testAFileWithCrLineEndingsImportsItsRows(): void
    {
        ['id' => $id, 'csvPath' => $csvPath] = $this->arrangeSingleRowSuccessfulCsvImport();
        file_put_contents($csvPath, str_replace("\n", "\r", $this->singleRowCsv()));

        $this->processInNewRun($id);

        $this->em->clear();
        self::assertSame(ImportStatus::COMPLETED, $this->imports->find($id)?->getStatus());
        self::assertSame(1, $this->countAllocationsForImport($id));
        $profile = $this->storedProfile($id);
        self::assertSame([1, ImportFileFormatProfile::LINE_ENDING_CR, 0], [$profile->records, $profile->lineEnding(), $profile->lineBreaksInFields]);
    }

    private function storedProfile(int $id): ImportFileFormatProfile
    {
        $this->em->clear();
        $profile = $this->imports->find($id)?->getFormatProfile();
        self::assertInstanceOf(ImportFileFormatProfile::class, $profile);

        return $profile;
    }
}
