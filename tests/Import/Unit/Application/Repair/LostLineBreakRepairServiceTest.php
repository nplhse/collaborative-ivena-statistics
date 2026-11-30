<?php

declare(strict_types=1);

namespace App\Tests\Import\Unit\Application\Repair;

use App\Import\Application\Contracts\LostLineBreakTextStoreInterface;
use App\Import\Application\Factory\RowReaderFactory;
use App\Import\Application\Repair\ImportSourceFileGate;
use App\Import\Application\Repair\LostLineBreakField;
use App\Import\Application\Repair\LostLineBreakRepairService;
use App\Import\Application\Service\ImportFileStorage;
use App\Import\Domain\Enum\ImportType;
use App\Import\Infrastructure\Adapter\SplCsvStreamFactory;
use App\Import\Infrastructure\Charset\EncodingDetector;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;

/**
 * #1006: remarks stored before #1003 lost the line breaks of their quoted CSV field.
 *
 * Source file of the closure import, four records:
 * 1. remark "Zeile eins⏎Zeile zwei", stored flattened as "Zeile einsZeile zwei" → restorable
 * 2. remark "Schon⏎richtig", stored with its line break → intact
 * 3. remark "a⏎b c" and 4. remark "ab⏎ c": both flatten to "ab c" → ambiguous
 */
final class LostLineBreakRepairServiceTest extends TestCase
{
    private const int IMPORT_ID = 7;

    private string $projectDir;

    protected function setUp(): void
    {
        $this->projectDir = sys_get_temp_dir().'/lost-line-breaks-'.bin2hex(random_bytes(4));
        new Filesystem()->dumpFile(Path::join($this->projectDir, 'var/imports/closures.csv'), implode("\n", [
            '"Bemerkung";"Krankenhausinterne Bemerkung"',
            "\"Zeile eins\nZeile zwei\";\"\"",
            "\"Schon\nrichtig\";\"\"",
            "\"a\nb c\";\"\"",
            "\"ab\n c\";\"intern\"",
            '',
        ]));
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->projectDir);

        parent::tearDown();
    }

    public function testFlattenJoinsLinesWithoutSeparator(): void
    {
        $flat = LostLineBreakRepairService::flatten("Zeile eins\nZeile zwei\n");

        self::assertSame('Zeile einsZeile zwei', $flat);
    }

    public function testReportCountsPerField(): void
    {
        $service = $this->service(['Zeile einsZeile zwei', "Schon\nrichtig", 'ab c']);

        $reports = $service->run(ImportType::CLOSURE, self::IMPORT_ID, true);

        self::assertCount(1, $reports);
        $remark = $reports[0]->fields[0];
        self::assertSame(
            ['values' => 4, 'intact' => 1, 'affected' => 1, 'repaired' => 0, 'ambiguous' => 1],
            [
                'values' => $remark->valuesWithBreaks,
                'intact' => $remark->intactRows,
                'affected' => $remark->affectedRows,
                'repaired' => $remark->repairedRows,
                'ambiguous' => $remark->ambiguousValues,
            ],
        );
        self::assertSame(0, $reports[0]->fields[1]->valuesWithBreaks, 'internal remarks have no line breaks');
    }

    /**
     * @param list<string> $storedRemarks remarks of the import's closure rows
     */
    private function service(array $storedRemarks): LostLineBreakRepairService
    {
        $store = $this->createStub(LostLineBreakTextStoreInterface::class);
        $store->method('imports')->willReturn([
            ['id' => self::IMPORT_ID, 'type' => ImportType::CLOSURE->value, 'file_path' => 'var/imports/closures.csv', 'hospital' => 'Hospital'],
        ]);
        $store->method('countByValue')->willReturnCallback(
            static fn (LostLineBreakField $field, int $importId, array $values): array => LostLineBreakField::ClosureRemark === $field
                ? array_count_values(array_values(array_intersect($storedRemarks, $values)))
                : [],
        );

        $fileStorage = new ImportFileStorage($this->projectDir, Path::join($this->projectDir, 'var/imports'), new Filesystem(), new NullLogger());

        return new LostLineBreakRepairService(
            $store,
            new ImportSourceFileGate($fileStorage),
            $fileStorage,
            new RowReaderFactory(new EncodingDetector(), new SplCsvStreamFactory(new NullLogger())),
        );
    }
}
