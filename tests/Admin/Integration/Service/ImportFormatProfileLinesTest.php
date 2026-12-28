<?php

declare(strict_types=1);

namespace App\Tests\Admin\Integration\Service;

use App\Admin\Application\Service\ImportFormatProfileLines;
use App\Import\Domain\ValueObject\ImportFileFormatProfile;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Translation\LocaleSwitcher;

/**
 * The format profile lines with the real catalogues (#1993). The admin detail page that shows them is tested in
 * ImportCrudControllerTest.
 */
final class ImportFormatProfileLinesTest extends KernelTestCase
{
    public function testAClosureFileShowsEveryLine(): void
    {
        self::assertSame([
            'encoding' => 'ISO-8859-1 without byte order mark',
            'line_endings' => 'Mixed (records ending with CRLF: 4, LF: 1, CR: 0); line breaks inside fields: 6',
            'quoting' => 'Partly quoted (2 of 52 fields)',
            'records' => '4 records, 2 of them over several lines (up to 3 lines); longest: record 3 with 180 bytes',
            'closure_layout' => 'Grouped: 1 record lists several departments',
            'columns' => '13 columns; 1 record with another column count',
            'unknown_columns' => 'gruppen_tag, <b>x</b>',
        ], $this->lines('en', $this->profile()));
    }

    public function testGermanTexts(): void
    {
        $lines = $this->lines('de', $this->profile());

        self::assertSame('Teilweise in Anführungszeichen (2 von 52 Feldern)', $lines['quoting']);
        self::assertSame('Gruppiert: 1 Datensatz nennt mehrere Abteilungen', $lines['closure_layout']);
    }

    public function testOneLinePerRecordUsesTheSingular(): void
    {
        $profile = $this->profile(multiLineRecords: 0, maxLinesPerRecord: 1, unknownColumns: []);

        self::assertStringStartsWith('4 records, 0 of them over several lines (up to 1 line);', $this->lines('en', $profile)['records']);
        self::assertStringStartsWith('4 Datensätze, davon 0 über mehrere Zeilen (bis zu 1 Zeile);', $this->lines('de', $profile)['records']);
        self::assertSame('None', $this->lines('en', $profile)['unknown_columns']);
    }

    public function testAFileWithoutClosureLayoutHasNoLayoutLine(): void
    {
        self::assertArrayNotHasKey('closure_layout', $this->lines('en', $this->profile(groupedRecords: null)));
    }

    /**
     * @return array<string, string>
     */
    private function lines(string $locale, ImportFileFormatProfile $profile): array
    {
        /** @var LocaleSwitcher $switcher */
        $switcher = self::getContainer()->get(LocaleSwitcher::class);
        /** @var ImportFormatProfileLines $lines */
        $lines = self::getContainer()->get(ImportFormatProfileLines::class);

        return $switcher->runWithLocale($locale, static fn (): array => $lines->of($profile));
    }

    /**
     * @param list<string> $unknownColumns
     */
    private function profile(int $multiLineRecords = 2, int $maxLinesPerRecord = 3, array $unknownColumns = ['gruppen_tag', '<b>x</b>'], ?int $groupedRecords = 1): ImportFileFormatProfile
    {
        return new ImportFileFormatProfile('ISO-8859-1', false, ['crlf' => 4, 'lf' => 1, 'cr' => 0], 6, 2, 50, 4, $multiLineRecords, $maxLinesPerRecord, 180, 3, 13, 1, $unknownColumns, $groupedRecords);
    }
}
