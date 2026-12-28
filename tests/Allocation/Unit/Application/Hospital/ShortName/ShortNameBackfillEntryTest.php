<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Unit\Application\Hospital\ShortName;

use App\Allocation\Application\Hospital\ShortName\ShortNameBackfillEntry;
use App\Allocation\Application\Hospital\ShortName\ShortNameMatch;
use App\Allocation\Application\Hospital\ShortName\ShortNameMatchOutcome;
use PHPUnit\Framework\TestCase;

final class ShortNameBackfillEntryTest extends TestCase
{
    public function testCatalogNameNotFoundInThatHospitalsFilesIsAConflictEvenWhenAmbiguous(): void
    {
        // A catalog entry (1) named exactly like the short name; the files are those of hospital 2, scored 0.86.
        $entry = $this->entry(new ShortNameMatch(ShortNameMatchOutcome::Ambiguous, 1, 1.0, 0.86), [2 => 500]);

        self::assertTrue($entry->isCatalogConflict());
    }

    public function testCatalogNameFoundInThatHospitalsFilesIsNoConflict(): void
    {
        $entry = $this->entry(new ShortNameMatch(ShortNameMatchOutcome::Assigned, 1, 1.0, 0.4), [1 => 500, 2 => 3]);

        self::assertFalse($entry->isCatalogConflict());
    }

    public function testSimilarNameIsNoConflict(): void
    {
        $entry = $this->entry(new ShortNameMatch(ShortNameMatchOutcome::NotInOwnFiles, 1, 0.8, 0.2), [2 => 500]);

        self::assertFalse($entry->isCatalogConflict());
    }

    /**
     * @param array<int, int> $rowsByHospital
     */
    private function entry(ShortNameMatch $match, array $rowsByHospital): ShortNameBackfillEntry
    {
        return new ShortNameBackfillEntry('KH Nord', $match, existing: false, assignedAsOnlyName: false, hospitalId: null, rowsByHospital: $rowsByHospital);
    }
}
