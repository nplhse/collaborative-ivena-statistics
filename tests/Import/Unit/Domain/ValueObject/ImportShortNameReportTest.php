<?php

declare(strict_types=1);

namespace App\Tests\Import\Unit\Domain\ValueObject;

use App\Import\Domain\ValueObject\ImportShortNameReport;
use PHPUnit\Framework\TestCase;

final class ImportShortNameReportTest extends TestCase
{
    public function testRoundTripThroughTheStoredArray(): void
    {
        $report = new ImportShortNameReport([2 => 240, 3 => 1], ['Praxis Ost' => 5], 'KH Nord', [2 => ['2026-01-01', '2026-03-31']]);

        // jsonb returns object keys as strings.
        $stored = json_decode((string) json_encode($report->toArray()), true);
        self::assertIsArray($stored);
        $read = ImportShortNameReport::fromArray($stored);

        self::assertEquals($report, $read);
        self::assertSame(241, $read?->otherHospitalRowCount());
        self::assertSame(5, $read->unknownNameRowCount());
    }

    public function testUnknownVersionOrNothingStoredGivesNoReport(): void
    {
        self::assertNull(ImportShortNameReport::fromArray(null));
        self::assertNull(ImportShortNameReport::fromArray(['version' => 99, 'other_hospitals' => [2 => 1]]));
    }
}
