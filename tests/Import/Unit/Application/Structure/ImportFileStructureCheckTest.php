<?php

declare(strict_types=1);

namespace App\Tests\Import\Unit\Application\Structure;

use App\Import\Application\Factory\RowReaderFactory;
use App\Import\Application\Structure\ImportFileStructureCheck;
use App\Import\Application\Structure\ImportFileStructureProblem;
use App\Import\Domain\Enum\ImportType;
use App\Import\Infrastructure\Adapter\SplCsvStreamFactory;
use App\Import\Infrastructure\Charset\EncodingDetector;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * #1005: the structural pre-check of a source file. The closure header below has the 13 required columns plus
 * "Bemerkung"; every record has 14 fields unless a test says otherwise.
 */
final class ImportFileStructureCheckTest extends TestCase
{
    private const array CLOSURE_HEADER = [
        'Krankenhaus-Kurzname', 'Fachgebiet', 'Fachbereich', 'Behandlungsdringlichkeit', 'Grund', 'Typ',
        'Datum (Schließungs-Beginn)', 'Uhrzeit (Schließungs-Beginn)', 'Datum (Schließungs-Ende)',
        'Uhrzeit (Schließungs-Ende)', 'Schließungs-Dauer (Minuten)', 'Eingetragen am', 'Geändert am', 'Bemerkung',
    ];

    private ImportFileStructureCheck $check;

    /** @var list<string> */
    private array $files = [];

    protected function setUp(): void
    {
        $this->check = new ImportFileStructureCheck(new RowReaderFactory(new EncodingDetector(), new SplCsvStreamFactory(new NullLogger())));
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }
    }

    public function testAFileWithAllColumnsAndMatchingRecordsPasses(): void
    {
        $file = $this->writeFile(self::CLOSURE_HEADER, array_fill(0, 20, 14));

        $problem = $this->check->inspect($file, ImportType::CLOSURE)->problem;

        self::assertNull($problem);
    }

    public function testAMissingRequiredColumnFails(): void
    {
        $header = array_values(array_diff(self::CLOSURE_HEADER, ['Fachbereich', 'Typ']));
        $file = $this->writeFile($header, array_fill(0, 3, 12));

        $problem = $this->check->inspect($file, ImportType::CLOSURE)->problem;

        self::assertInstanceOf(ImportFileStructureProblem::class, $problem);
        self::assertSame(['fachbereich', 'typ'], $problem->missingHeaders);
        self::assertSame(0, $problem->mismatchedRecords);
        self::assertStringStartsWith('FORMAT_UNSUPPORTED | Unsupported file layout | missing columns: fachbereich, typ | records: 3', $problem->message());
    }

    public function testTenPercentOfRecordsWithAnotherColumnCountFail(): void
    {
        // 100 records, 10 of them with 3 fields (records 2–11 count from the header as record 1).
        $file = $this->writeFile(self::CLOSURE_HEADER, [...array_fill(0, 10, 3), ...array_fill(0, 90, 14)]);

        $problem = $this->check->inspect($file, ImportType::CLOSURE)->problem;

        self::assertInstanceOf(ImportFileStructureProblem::class, $problem);
        self::assertSame([100, 14, 10, 2], [$problem->records, $problem->headerColumns, $problem->mismatchedRecords, $problem->firstMismatchedRecord]);
        self::assertSame(
            'FORMAT_UNSUPPORTED | Unsupported file layout | records: 100 | header columns: 14 | records with another column count: 10 | first at record 2',
            $problem->message(),
        );
    }

    /**
     * @param list<int> $fieldsPerRecord
     */
    #[DataProvider('fewerBrokenRecordsProvider')]
    public function testFewerBrokenRecordsStillPass(array $fieldsPerRecord): void
    {
        $file = $this->writeFile(self::CLOSURE_HEADER, $fieldsPerRecord);

        $problem = $this->check->inspect($file, ImportType::CLOSURE)->problem;

        self::assertNull($problem);
    }

    /**
     * @return iterable<string, array{list<int>}>
     */
    public static function fewerBrokenRecordsProvider(): iterable
    {
        yield '9 broken records are below the minimum of 10' => [[...array_fill(0, 9, 3), ...array_fill(0, 11, 14)]];
        yield '10 of 101 records are below 10 %' => [[...array_fill(0, 10, 3), ...array_fill(0, 91, 14)]];
    }

    public function testAllocationFilesNeedTheAllocationColumns(): void
    {
        $file = $this->writeFile(self::CLOSURE_HEADER, [14]);

        $problem = $this->check->inspect($file, ImportType::ALLOCATION)->problem;

        self::assertInstanceOf(ImportFileStructureProblem::class, $problem);
        self::assertContains('pzc', $problem->missingHeaders);
        self::assertNotContains('fachbereich', $problem->missingHeaders);
    }

    /**
     * @param list<string> $header
     * @param list<int>    $fieldsPerRecord
     */
    private function writeFile(array $header, array $fieldsPerRecord): string
    {
        $lines = [implode(';', array_map(static fn (string $h): string => '"'.$h.'"', $header))];
        foreach ($fieldsPerRecord as $i => $fields) {
            $lines[] = implode(';', array_map(static fn (int $f): string => '"v'.$i.'_'.$f.'"', range(1, $fields)));
        }
        $file = tempnam(sys_get_temp_dir(), 'structure-check-');
        self::assertIsString($file);
        file_put_contents($file, implode("\n", $lines)."\n");
        $this->files[] = $file;

        return $file;
    }
}
