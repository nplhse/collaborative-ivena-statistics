<?php

declare(strict_types=1);

namespace App\Tests\Import\Contract;

use App\Import\Application\Contracts\RowReaderInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Expectations every RowReaderInterface meets, taken from SplCsvRowReader: header names normalised to unique
 * snake_case, rows in source order with trimmed cells, rows without content skipped, associative rows fitted to the
 * header.
 */
abstract class RowReaderContract extends TestCase
{
    /**
     * @param list<string> $rawHeader
     * @param list<string> $expected
     */
    #[DataProvider('normalisedHeaders')]
    public function testHeaderNamesAreNormalisedToSnakeCase(array $rawHeader, array $expected): void
    {
        $reader = $this->reader($rawHeader, []);

        $header = $reader->header();

        self::assertSame($expected, $header);
    }

    /**
     * @return iterable<string, array{0: list<string>, 1: list<string>}>
     */
    public static function normalisedHeaders(): iterable
    {
        yield 'lower case, spaces become underscores' => [['Ärztlich Begleitet', 'PZC und Text'], ['aerztlich_begleitet', 'pzc_und_text']];
        yield 'umlauts and ß spelled out' => [['Größe', 'Übergabe', 'Öffnung'], ['groesse', 'uebergabe', 'oeffnung']];
        yield 'decomposed umlaut spelled out' => [["A\u{0308}rztlich"], ['aerztlich']];
        yield 'surrounding blanks dropped' => [['  Alter  '], ['alter']];
        yield 'punctuation becomes one underscore' => [['Datum (Erstellungsdatum)', 'MANV-ID'], ['datum_erstellungsdatum', 'manv_id']];
        yield 'repeated names numbered from 2' => [['Alter', 'Alter', 'Alter'], ['alter', 'alter_2', 'alter_3']];
        yield 'empty name named after its column' => [['A', '', 'C'], ['a', 'col_2', 'c']];
    }

    public function testRowsAreYieldedInSourceOrder(): void
    {
        $reader = $this->reader(['A', 'B'], [['1', '2'], ['3', '4'], ['5', '6']]);

        $rows = iterator_to_array($reader->rows(), false);

        self::assertSame([['1', '2'], ['3', '4'], ['5', '6']], $rows);
    }

    public function testRowsKeepTheirOwnNumberOfCells(): void
    {
        $reader = $this->reader(['A', 'B'], [['1'], ['2', '3', '4']]);

        $rows = iterator_to_array($reader->rows(), false);

        self::assertSame([['1'], ['2', '3', '4']], $rows);
    }

    public function testCellsAreTrimmed(): void
    {
        $reader = $this->reader(['A', 'B'], [['  1 ', ' 2']]);

        $rows = iterator_to_array($reader->rows(), false);

        self::assertSame([['1', '2']], $rows);
    }

    public function testRowsWithOnlyBlankCellsAreSkipped(): void
    {
        $reader = $this->reader(['A', 'B'], [['1', '2'], ['', '  '], ['3', '4']]);

        $rows = iterator_to_array($reader->rows(), false);

        self::assertSame([['1', '2'], ['3', '4']], $rows);
    }

    public function testAHeaderWithoutRowsYieldsNoRows(): void
    {
        $reader = $this->reader(['A', 'B'], []);

        $rows = iterator_to_array($reader->rows(), false);

        self::assertSame([], $rows);
    }

    public function testAHeaderWithoutRowsYieldsNoAssociativeRows(): void
    {
        $reader = $this->reader(['A', 'B'], []);

        $rows = iterator_to_array($reader->rowsAssoc(), false);

        self::assertSame([], $rows);
    }

    public function testAssociativeRowsAreKeyedByTheNormalisedHeader(): void
    {
        $reader = $this->reader(['Geschlecht', 'Alter'], [['W', '74'], ['M', '65']]);

        $rows = iterator_to_array($reader->rowsAssoc(), false);

        self::assertSame([['geschlecht' => 'W', 'alter' => '74'], ['geschlecht' => 'M', 'alter' => '65']], $rows);
    }

    public function testAssociativeRowsFillMissingCellsWithEmptyStrings(): void
    {
        $reader = $this->reader(['A', 'B', 'C'], [['1', '2']]);

        $rows = iterator_to_array($reader->rowsAssoc(), false);

        self::assertSame([['a' => '1', 'b' => '2', 'c' => '']], $rows);
    }

    public function testAssociativeRowsDropCellsBeyondTheHeader(): void
    {
        $reader = $this->reader(['A', 'B'], [['1', '2', '3']]);

        $rows = iterator_to_array($reader->rowsAssoc(), false);

        self::assertSame([['a' => '1', 'b' => '2']], $rows);
    }

    /**
     * A reader over a source with this header line followed by these rows.
     *
     * @param list<string>       $rawHeader
     * @param list<list<string>> $rows
     */
    abstract protected function reader(array $rawHeader, array $rows): RowReaderInterface;
}
