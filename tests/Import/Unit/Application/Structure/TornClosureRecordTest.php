<?php

declare(strict_types=1);

namespace App\Tests\Import\Unit\Application\Structure;

use App\Import\Application\Structure\TornClosureRecord;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Seven columns: supply area, start date, remark, internal remark, recorded at, changed at, type.
 */
final class TornClosureRecordTest extends TestCase
{
    private const array HEADER = ['khs_versorgungsgebiet', 'datum_schliessungs_beginn', 'bemerkung', 'krankenhausinterne_bemerkung', 'eingetragen_am', 'geaendert_am', 'typ'];

    private const array RECORD = ['6', '07.03.2026', '', 'Station \Nord" zu.', '', '', ''];

    private const array MIDDLE = ['<br />Zweite Zeile', '', '', '', '', '', ''];

    private const array LAST = ['<br />Ende."', '07.03.2026 03:45', '07.03.2026 04:00', 'Klinik', '', '', ''];

    public function testThePiecesGoBackToTheRemarkAndTheColumnsAfterIt(): void
    {
        $joined = $this->torn()->join([self::RECORD, self::MIDDLE, self::LAST]);

        self::assertSame(
            ['6', '07.03.2026', '', "Station \\Nord\" zu.\n<br />Zweite Zeile\n<br />Ende.\"", '07.03.2026 03:45', '07.03.2026 04:00', 'Klinik'],
            $joined,
        );
    }

    /**
     * The first remark was torn, so the last piece also holds the internal remark.
     */
    public function testATornFirstRemarkKeepsTheInternalRemark(): void
    {
        $joined = $this->torn()->join([
            ['6', '07.03.2026', 'Hinweis', '', '', '', ''],
            ['<br />Ende', 'intern', '07.03.2026 03:45', '07.03.2026 04:00', 'Klinik', '', ''],
        ]);

        self::assertSame(['6', '07.03.2026', "Hinweis\n<br />Ende", 'intern', '07.03.2026 03:45', '07.03.2026 04:00', 'Klinik'], $joined);
    }

    /**
     * @param non-empty-list<list<string>> $records
     */
    #[DataProvider('provideRecordsThatDoNotFit')]
    public function testRecordsThatDoNotFitAreNotJoined(array $records): void
    {
        self::assertNull($this->torn()->join($records));
    }

    /**
     * @return iterable<string, array{non-empty-list<list<string>>}>
     */
    public static function provideRecordsThatDoNotFit(): iterable
    {
        yield 'the record is complete' => [[['6', '07.03.2026', '', 'x', '07.03.2026 03:45', '07.03.2026 04:00', 'Klinik'], self::LAST]];
        yield 'a piece in between holds other values' => [[self::RECORD, ['<br />x', 'y', '', '', '', '', ''], self::LAST]];
        yield 'no timestamp after the remark' => [[self::RECORD, ['<br />Ende', 'x', '07.03.2026 04:00', 'Klinik', '', '', '']]];
        yield 'no type' => [[self::RECORD, ['<br />Ende', '07.03.2026 03:45', '07.03.2026 04:00', '', '', '', '']]];
        yield 'a value beyond the last column' => [[self::RECORD, ['<br />Ende', '07.03.2026 03:45', '07.03.2026 04:00', 'Klinik', 'x', '', '']]];
        yield 'no piece follows' => [[self::RECORD]];
    }

    public function testAFileWithoutTheClosureColumnsIsNotHandled(): void
    {
        self::assertNull(TornClosureRecord::forHeader(['bemerkung', 'eingetragen_am', 'geaendert_am', 'typ']));
    }

    private function torn(): TornClosureRecord
    {
        $torn = TornClosureRecord::forHeader(self::HEADER);
        self::assertNotNull($torn);

        return $torn;
    }
}
