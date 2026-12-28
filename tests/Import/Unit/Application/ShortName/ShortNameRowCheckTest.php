<?php

declare(strict_types=1);

namespace App\Tests\Import\Unit\Application\ShortName;

use App\Import\Application\ShortName\ShortNameRowCheck;
use PHPUnit\Framework\TestCase;

final class ShortNameRowCheckTest extends TestCase
{
    private const int NORD = 1;
    private const int SUED = 2;
    private const int WEST = 3;

    public function testRowsAreSortedByTheHospitalOfTheirShortName(): void
    {
        // Klinikum Nord (1) imports a file with 4 own rows, 3 of Kreiskrankenhaus Süd (2), 1 of Klinik West (3),
        // 2 with an unassigned name, 1 with a name nobody knows and 1 without a name.
        $check = new ShortNameRowCheck(self::NORD, [
            'klinikum nord' => self::NORD,
            'kkh süd' => self::SUED,
            'klinik west' => self::WEST,
            'notaufnahme mitte' => null,
        ]);

        $names = [
            'Klinikum Nord', 'KKH Süd', 'klinikum  nord', 'KKH Süd', 'Notaufnahme Mitte', 'Klinikum Nord',
            'Klinik West', 'kkh SÜD', 'Praxis Ost', 'notaufnahme mitte', '', 'Klinikum Nord',
        ];
        $skipped = [];
        foreach ($names as $name) {
            $skipped[] = $check->skips(['krankenhaus_kurzname' => $name]);
        }

        self::assertSame([false, true, false, true, true, false, true, true, true, true, false, false], $skipped);

        $report = $check->report();
        self::assertSame([self::SUED => 3, self::WEST => 1], $report->otherHospitalRows);
        // The first spelling found names the entry.
        self::assertSame(['Notaufnahme Mitte' => 2, 'Praxis Ost' => 1], $report->unknownNameRows);
        self::assertSame(4, $report->otherHospitalRowCount());
        self::assertSame(3, $report->unknownNameRowCount());
    }

    public function testThePeriodOfTheRowsOfAnotherHospitalIsReported(): void
    {
        $check = new ShortNameRowCheck(self::NORD, ['klinikum nord' => self::NORD, 'kkh süd' => self::SUED, 'klinik west' => self::WEST]);
        foreach ([['KKH Süd', '15.02.2026'], ['KKH Süd', '03.01.26'], ['Klinikum Nord', '01.01.2026'], ['KKH Süd', ''], ['KKH Süd', '31.03.2026'], ['Klinik West', 'x']] as [$name, $day]) {
            $check->skips(['krankenhaus_kurzname' => $name, 'datum_erstellungsdatum' => $day]);
        }

        $report = $check->report();
        self::assertSame([self::SUED => ['2026-01-03', '2026-03-31']], $report->otherHospitalPeriods);
        self::assertSame([self::SUED => 4, self::WEST => 1], $report->otherHospitalRows);
    }

    public function testARowWithoutTheColumnIsImported(): void
    {
        $check = new ShortNameRowCheck(self::NORD, ['kkh süd' => self::SUED]);

        self::assertFalse($check->skips(['zuweisungsgrund' => 'x']));
        self::assertTrue($check->report()->isEmpty());
    }

    public function testTheOwnerOfANameIsLookedUpWithoutCountingIt(): void
    {
        $check = new ShortNameRowCheck(self::NORD, ['klinikum nord' => self::NORD, 'kkh süd' => self::SUED, 'praxis ost' => null]);

        self::assertSame(self::SUED, $check->otherHospitalOfName('  kkh SÜD '));
        self::assertNull($check->otherHospitalOfName('Klinikum Nord'), 'the selected hospital');
        self::assertNull($check->otherHospitalOfName('Praxis Ost'), 'unassigned');
        self::assertNull($check->otherHospitalOfName('Unbekannt'));
        self::assertTrue($check->report()->isEmpty());
    }

    public function testAnAssignedNameIsReportedOnlyWhileItBelongsToTheHospital(): void
    {
        self::assertSame('KH Nord', new ShortNameRowCheck(self::NORD, ['kh nord' => self::NORD], 'KH Nord')->report()->assignedName);
        self::assertNull(new ShortNameRowCheck(self::NORD, ['kh nord' => null], 'KH Nord')->report()->assignedName, 'released');
    }
}
