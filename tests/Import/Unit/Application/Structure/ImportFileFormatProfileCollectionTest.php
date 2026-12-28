<?php

declare(strict_types=1);

namespace App\Tests\Import\Unit\Application\Structure;

use App\Import\Application\Factory\RowReaderFactory;
use App\Import\Application\Structure\ImportFileStructureCheck;
use App\Import\Domain\Enum\ImportType;
use App\Import\Domain\ValueObject\ImportFileFormatProfile;
use App\Import\Infrastructure\Adapter\SplCsvStreamFactory;
use App\Import\Infrastructure\Charset\EncodingDetector;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * #1993: the format profile that the structure check collects while it reads a file. The files are written byte by
 * byte; header names are already in their normalized form, so they read as written. The closure header has the 13
 * required columns, so every closure record below has 13 fields.
 */
final class ImportFileFormatProfileCollectionTest extends TestCase
{
    private const string CLOSURE_HEADER = 'krankenhaus_kurzname;fachgebiet;fachbereich;behandlungsdringlichkeit;grund;typ;'
        .'datum_schliessungs_beginn;uhrzeit_schliessungs_beginn;datum_schliessungs_ende;uhrzeit_schliessungs_ende;'
        .'schliessungs_dauer_minuten;eingetragen_am;geaendert_am';

    /** 13 unquoted fields, 25 bytes. */
    private const string RECORD = 'KH;A;B;C;D;E;F;G;H;I;J;K;L';

    private ImportFileStructureCheck $check;

    /** @var list<string> */
    private array $files = [];

    protected function setUp(): void
    {
        $this->check = new ImportFileStructureCheck(new RowReaderFactory(new EncodingDetector(), new SplCsvStreamFactory(new NullLogger())));
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), $this->files);
    }

    public function testAnAsciiFileReadsAsUtf8WithoutByteOrderMark(): void
    {
        $profile = $this->profile(self::CLOSURE_HEADER."\n".self::RECORD."\n");

        self::assertSame(['UTF-8', false], [$profile->encoding, $profile->byteOrderMark]);
    }

    public function testAUtf8FileWithByteOrderMark(): void
    {
        $profile = $this->profile("\u{FEFF}".self::CLOSURE_HEADER."\n".str_replace('A', 'Ä', self::RECORD)."\n");

        self::assertSame(['UTF-8', true], [$profile->encoding, $profile->byteOrderMark]);
        self::assertSame(13, $profile->headerColumns, 'The byte order mark is not part of the first header name.');
    }

    public function testAnIso88591File(): void
    {
        $profile = $this->profile(self::CLOSURE_HEADER."\n".str_replace('A', "\xC4", self::RECORD)."\n");

        self::assertSame(['ISO-8859-1', false], [$profile->encoding, $profile->byteOrderMark]);
    }

    public function testRecordsEndingWithCrlf(): void
    {
        $profile = $this->profile(self::CLOSURE_HEADER."\r\n".self::RECORD."\r\n".self::RECORD."\r\n");

        self::assertSame(['crlf' => 3, 'lf' => 0, 'cr' => 0], $profile->recordEndings);
        self::assertSame(ImportFileFormatProfile::LINE_ENDING_CRLF, $profile->lineEnding());
        self::assertSame(0, $profile->lineBreaksInFields);
    }

    public function testALastRecordWithoutLineBreakIsNotCounted(): void
    {
        $profile = $this->profile(self::CLOSURE_HEADER."\n".self::RECORD."\n".self::RECORD);

        self::assertSame(['crlf' => 0, 'lf' => 2, 'cr' => 0], $profile->recordEndings);
        self::assertSame(ImportFileFormatProfile::LINE_ENDING_LF, $profile->lineEnding());
        self::assertSame(2, $profile->records);
    }

    public function testMixedRecordEndings(): void
    {
        $profile = $this->profile(self::CLOSURE_HEADER."\r\n".self::RECORD."\n");

        self::assertSame(['crlf' => 1, 'lf' => 1, 'cr' => 0], $profile->recordEndings);
        self::assertSame(ImportFileFormatProfile::LINE_ENDING_MIXED, $profile->lineEnding());
    }

    public function testUnquotedFields(): void
    {
        $profile = $this->profile(self::CLOSURE_HEADER."\n".self::RECORD."\n");

        self::assertSame([0, 26], [$profile->quotedFields, $profile->unquotedFields]);
        self::assertSame(ImportFileFormatProfile::QUOTING_NONE, $profile->quoting());
    }

    public function testEveryFieldQuotedIncludingEmptyFieldsAndUnescapedInnerQuotes(): void
    {
        $quoted = static fn (string $line): string => '"'.str_replace(';', '";"', $line).'"';
        // `"STEMI "OMI""` keeps its inner quotes unescaped, as some IVENA exports do; the grund field is empty.
        $record = str_replace(['"A"', '"D"'], ['"STEMI "OMI""', '""'], $quoted(self::RECORD));

        $profile = $this->profile($quoted(self::CLOSURE_HEADER)."\n".$record."\n");

        self::assertSame([26, 0], [$profile->quotedFields, $profile->unquotedFields]);
        self::assertSame(ImportFileFormatProfile::QUOTING_ALL, $profile->quoting());
        self::assertSame(0, $profile->recordsWithOtherColumnCount);
    }

    public function testPartlyQuotedFields(): void
    {
        // Unquoted header, one quoted field in the record: 1 quoted, 13 + 12 unquoted.
        $profile = $this->profile(self::CLOSURE_HEADER."\n".str_replace('D', '"D"', self::RECORD)."\n");

        self::assertSame([1, 25], [$profile->quotedFields, $profile->unquotedFields]);
        self::assertSame(ImportFileFormatProfile::QUOTING_PARTIAL, $profile->quoting());
    }

    public function testARecordSpanningSeveralLinesAndTheLongestRecord(): void
    {
        // Record 2 is short; record 3 has a grund field over three lines (LF inside, CRLF at the end).
        $long = str_replace(';D;', ";\"Zeile 1\nZeile 2\nZeile 3\";", self::RECORD);
        $profile = $this->profile(self::CLOSURE_HEADER."\r\n".self::RECORD."\r\n".$long."\r\n");

        self::assertSame(2, $profile->records);
        self::assertSame([1, 3], [$profile->multiLineRecords, $profile->maxLinesPerRecord]);
        self::assertSame(2, $profile->lineBreaksInFields);
        self::assertSame(['crlf' => 3, 'lf' => 0, 'cr' => 0], $profile->recordEndings);
        self::assertSame([\strlen($long), 3], [$profile->longestRecordBytes, $profile->longestRecord]);
        self::assertSame(ImportFileFormatProfile::CLOSURE_LAYOUT_FLAT, $profile->closureLayout(), 'A line break in grund does not group a record.');
    }

    public function testSingleLineRecords(): void
    {
        $profile = $this->profile(self::CLOSURE_HEADER."\n".self::RECORD."\n".self::RECORD."\n");

        self::assertSame([0, 1], [$profile->multiLineRecords, $profile->maxLinesPerRecord]);
        self::assertSame([\strlen(self::RECORD), 2], [$profile->longestRecordBytes, $profile->longestRecord], 'The first of equally long records.');
    }

    public function testAClosureFileWithGroupedRecords(): void
    {
        // Record 2 lists two departments in one record (speciality, department and care level one per line), record 3
        // is one department.
        $grouped = str_replace('KH;A;B;C;', "KH;\"Chirurgie\nInnere\";\"Chir. Intensiv\nInt. Intensiv\";\"Notfall\nStationär\";", self::RECORD);
        $profile = $this->profile(self::CLOSURE_HEADER."\n".$grouped."\n".self::RECORD."\n");

        self::assertSame(1, $profile->groupedRecords);
        self::assertSame(ImportFileFormatProfile::CLOSURE_LAYOUT_GROUPED, $profile->closureLayout());
        self::assertSame([1, 4, 3], [$profile->multiLineRecords, $profile->maxLinesPerRecord, $profile->lineBreaksInFields]);
    }

    public function testAFlatClosureFile(): void
    {
        $profile = $this->profile(self::CLOSURE_HEADER."\n".self::RECORD."\n");

        self::assertSame(0, $profile->groupedRecords);
        self::assertSame(ImportFileFormatProfile::CLOSURE_LAYOUT_FLAT, $profile->closureLayout());
    }

    public function testAllocationFilesHaveNoClosureLayout(): void
    {
        $profile = $this->profile($this->allocationHeader()."\n".self::RECORD."\n", ImportType::ALLOCATION);

        self::assertNull($profile->groupedRecords);
        self::assertNull($profile->closureLayout());
    }

    public function testColumnCountUnknownColumnsAndRecordsWithAnotherColumnCount(): void
    {
        // 13 required allocation columns, two IVENA columns the importer leaves out on purpose, the optional
        // "freitext" and one column nobody knows: 17. Only the last one is unknown.
        $header = $this->allocationHeader().';krankenhaus;khs_versorgungsgebiet;freitext;neue_spalte';
        $record = self::RECORD.';X;Y;Z;W';
        $short = 'KH;A;B';

        $profile = $this->profile($header."\n".$record."\n".$short."\n".$record."\n", ImportType::ALLOCATION);

        self::assertSame(17, $profile->headerColumns);
        self::assertSame(['neue_spalte'], $profile->unknownColumns);
        self::assertSame([3, 1], [$profile->records, $profile->recordsWithOtherColumnCount]);
    }

    public function testKnownIgnoredAllocationColumnsAreNotUnknown(): void
    {
        // One column of each group of known IVENA columns (#2331): calendar, practice, identifier, process field.
        $header = $this->allocationHeader().';wochentag_eintreffzeit;praxis_typ;funkrufname;transportprioritaet;wochentag';
        $record = self::RECORD.';Mo;A;B;C;D';

        $profile = $this->profile($header."\n".$record."\n", ImportType::ALLOCATION);

        self::assertSame(['wochentag'], $profile->unknownColumns);
    }

    public function testKnownIgnoredClosureColumnsAreNotUnknown(): void
    {
        $file = $this->write('krankenhaus_kurzname;krankenhaus;art_der_einrichtung;eingetragen_von;geaendert_von;wochentag_schliessungs_beginn;praxis_typ;barrierefreiheit;wochentag'."\n".'KH;X;Klinik;a;b;Mo;P;B;Mo'."\n");

        $result = $this->check->inspect($file, ImportType::CLOSURE);

        self::assertInstanceOf(ImportFileFormatProfile::class, $result->profile);
        self::assertSame(['wochentag'], $result->profile->unknownColumns);
    }

    public function testTheProfileIsCollectedForAFileWithAStructureProblem(): void
    {
        $file = $this->write('krankenhaus_kurzname;extra'."\n".'KH;X'."\n");

        $result = $this->check->inspect($file, ImportType::CLOSURE);

        self::assertNotNull($result->problem);
        self::assertInstanceOf(ImportFileFormatProfile::class, $result->profile);
        self::assertSame(['extra'], $result->profile->unknownColumns);
    }

    public function testAFileWithoutHeaderHasNoProfile(): void
    {
        $result = $this->check->inspect($this->write("\n"), ImportType::CLOSURE);

        self::assertNull($result->problem);
        self::assertNull($result->profile);
    }

    public function testTheVariantNamesTheFactsThatTellExportsApart(): void
    {
        $long = str_replace(';D;', ";\"Zeile 1\nZeile 2\";", self::RECORD);
        $profile = $this->profile("\u{FEFF}".self::CLOSURE_HEADER.";extra\r\n".$long.";X\r\n");

        self::assertSame(
            'UTF-8 with BOM | line endings CRLF | quoting partial | multi-line records | flat | 14 columns | unknown: extra',
            $profile->variant(),
        );
    }

    /**
     * The second record is torn after its remark: three records in the file, two after the repair (#3492).
     */
    public function testATornRecordCountsAsOneRepairedRecord(): void
    {
        $header = 'krankenhaus_kurzname;datum_schliessungs_beginn;bemerkung;eingetragen_am;geaendert_am;typ';

        $profile = $this->profile($header."\nKH;A;B;01.01.2026 10:00;01.01.2026 10:00;Klinik\nKH;A;B;;;\n<br />C;01.01.2026 10:00;01.01.2026 10:00;Klinik;;\n");

        self::assertSame([2, 1], [$profile->records, $profile->repairedRecords]);
    }

    private function allocationHeader(): string
    {
        return implode(';', ImportFileStructureCheck::requiredHeaders(ImportType::ALLOCATION));
    }

    private function profile(string $content, ImportType $type = ImportType::CLOSURE): ImportFileFormatProfile
    {
        $profile = $this->check->inspect($this->write($content), $type)->profile;
        self::assertInstanceOf(ImportFileFormatProfile::class, $profile);

        return $profile;
    }

    private function write(string $content): string
    {
        $file = tempnam(sys_get_temp_dir(), 'format-profile-');
        self::assertIsString($file);
        file_put_contents($file, $content);
        $this->files[] = $file;

        return $file;
    }
}
