<?php

declare(strict_types=1);

namespace App\Tests\Research\Unit\Application\Export;

use App\Research\Application\Export\ExportFile;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * One CSV file of an export run and its entry in the internal record (ADR 045).
 */
#[CoversClass(ExportFile::class)]
final class ExportFileTest extends TestCase
{
    public function testTheFileIsNamedAfterItsQuery(): void
    {
        $file = new ExportFile('urban', '/tmp/urban.csv', 2, 40, 'abc', 5);

        $fileName = $file->fileName();

        self::assertSame('urban.csv', $fileName);
    }

    public function testTheRecordListsTheGroupsPerCountOfHospitals(): void
    {
        // One group with 3 contributing hospitals, one with 5.
        $file = new ExportFile('urban', '/tmp/urban.csv', 2, 40, 'abc', 5, [3 => 1, 5 => 1]);

        $record = $file->toRecord();

        self::assertSame([['hospitals' => 3, 'groups' => 1], ['hospitals' => 5, 'groups' => 1]], $record['groups_by_hospitals']);
    }
}
