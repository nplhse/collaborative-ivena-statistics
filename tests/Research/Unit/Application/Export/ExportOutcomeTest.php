<?php

declare(strict_types=1);

namespace App\Tests\Research\Unit\Application\Export;

use App\Research\Application\Export\ExportFile;
use App\Research\Application\Export\ExportOutcome;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * An export run is blocked when a group of a file falls below the minimum of hospitals (ADR 045).
 */
#[CoversClass(ExportOutcome::class)]
final class ExportOutcomeTest extends TestCase
{
    public function testFilesWithoutGroupsBelowTheMinimumDoNotBlock(): void
    {
        $outcome = new ExportOutcome([$this->file()], [], 1);

        $blocked = $outcome->isBlocked();

        self::assertFalse($blocked);
    }

    public function testOneFileWithAGroupBelowTheMinimumBlocks(): void
    {
        $outcome = new ExportOutcome([$this->file(), $this->fileBelowTheMinimum()], [], 1);

        $blocked = $outcome->isBlocked();

        self::assertTrue($blocked);
    }

    public function testAnErrorIsAFailureNotABlock(): void
    {
        $outcome = new ExportOutcome([$this->fileBelowTheMinimum()], [], 1, 'timeout');

        $blocked = $outcome->isBlocked();

        self::assertFalse($blocked);
    }

    private function file(): ExportFile
    {
        return new ExportFile('urban', '/tmp/urban.csv', 2, 40, 'abc', 5, [3 => 1, 5 => 1]);
    }

    private function fileBelowTheMinimum(): ExportFile
    {
        return new ExportFile('rural', '/tmp/rural.csv', 1, 20, 'def', 1, [1 => 1], 1, [['location' => 'Rural']]);
    }
}
