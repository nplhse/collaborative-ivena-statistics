<?php

declare(strict_types=1);

namespace App\Tests\Import\Integration\Structure;

use App\Import\Application\Structure\ImportFileStructureCheck;
use App\Import\Application\Structure\ImportFileStructureProblem;
use App\Import\Domain\Enum\ImportType;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * #1005: the structural pre-check of a source file. The closure header below has the 13 required columns plus
 * "Bemerkung"; every record has 14 fields unless a test says otherwise.
 */
final class ImportFileStructureCheckTest extends KernelTestCase
{
    private const array CLOSURE_HEADER = [
        'Krankenhaus-Kurzname', 'Fachgebiet', 'Fachbereich', 'Behandlungsdringlichkeit', 'Grund', 'Typ',
        'Datum (Schließungs-Beginn)', 'Uhrzeit (Schließungs-Beginn)', 'Datum (Schließungs-Ende)',
        'Uhrzeit (Schließungs-Ende)', 'Schließungs-Dauer (Minuten)', 'Eingetragen am', 'Geändert am', 'Bemerkung',
    ];

    /** @var list<string> */
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }

        parent::tearDown();
    }

    public function testAFileWithAllColumnsAndMatchingRecordsPasses(): void
    {
        self::assertNull($this->check(self::CLOSURE_HEADER, array_fill(0, 20, 14)));
    }

    public function testAMissingRequiredColumnFails(): void
    {
        $header = array_values(array_diff(self::CLOSURE_HEADER, ['Fachbereich', 'Typ']));

        $problem = $this->check($header, array_fill(0, 3, 12));

        self::assertInstanceOf(ImportFileStructureProblem::class, $problem);
        self::assertSame(['fachbereich', 'typ'], $problem->missingHeaders);
        self::assertSame(0, $problem->mismatchedRecords);
        self::assertStringStartsWith('FORMAT_UNSUPPORTED | Unsupported file layout | missing columns: fachbereich, typ | records: 3', $problem->message());
    }

    public function testTenPercentOfRecordsWithAnotherColumnCountFail(): void
    {
        // 100 records, 10 of them with 3 fields (records 2–11 count from the header as record 1).
        $problem = $this->check(self::CLOSURE_HEADER, [...array_fill(0, 10, 3), ...array_fill(0, 90, 14)]);

        self::assertInstanceOf(ImportFileStructureProblem::class, $problem);
        self::assertSame([100, 14, 10, 2], [$problem->records, $problem->headerColumns, $problem->mismatchedRecords, $problem->firstMismatchedRecord]);
        self::assertSame(
            'FORMAT_UNSUPPORTED | Unsupported file layout | records: 100 | header columns: 14 | records with another column count: 10 | first at record 2',
            $problem->message(),
        );
    }

    public function testFewerBrokenRecordsStillPass(): void
    {
        // 9 broken records are below the minimum of 10; 10 of 101 records are below 10 %.
        self::assertNull($this->check(self::CLOSURE_HEADER, [...array_fill(0, 9, 3), ...array_fill(0, 11, 14)]));
        self::assertNull($this->check(self::CLOSURE_HEADER, [...array_fill(0, 10, 3), ...array_fill(0, 91, 14)]));
    }

    public function testAllocationFilesNeedTheAllocationColumns(): void
    {
        $problem = $this->check(self::CLOSURE_HEADER, [14], ImportType::ALLOCATION);

        self::assertInstanceOf(ImportFileStructureProblem::class, $problem);
        self::assertContains('pzc', $problem->missingHeaders);
        self::assertNotContains('fachbereich', $problem->missingHeaders);
    }

    /**
     * @param list<string> $header
     * @param list<int>    $fieldsPerRecord
     */
    private function check(array $header, array $fieldsPerRecord, ImportType $type = ImportType::CLOSURE): ?ImportFileStructureProblem
    {
        $lines = [implode(';', array_map(static fn (string $h): string => '"'.$h.'"', $header))];
        foreach ($fieldsPerRecord as $i => $fields) {
            $lines[] = implode(';', array_map(static fn (int $f): string => '"v'.$i.'_'.$f.'"', range(1, $fields)));
        }
        $file = tempnam(sys_get_temp_dir(), 'structure-check-');
        self::assertIsString($file);
        file_put_contents($file, implode("\n", $lines)."\n");
        $this->files[] = $file;

        return self::getContainer()->get(ImportFileStructureCheck::class)->check($file, $type);
    }
}
