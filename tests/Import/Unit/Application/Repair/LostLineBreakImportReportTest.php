<?php

declare(strict_types=1);

namespace App\Tests\Import\Unit\Application\Repair;

use App\Import\Application\Repair\LostLineBreakField;
use App\Import\Application\Repair\LostLineBreakFieldReport;
use App\Import\Application\Repair\LostLineBreakImportReport;
use App\Import\Domain\Enum\ImportSourceFileStatus;
use PHPUnit\Framework\TestCase;

final class LostLineBreakImportReportTest extends TestCase
{
    public function testSumsAffectedAndRepairedRowsOverAllFields(): void
    {
        $report = new LostLineBreakImportReport(7, 'Closure', 'Klinikum', ImportSourceFileStatus::Ready, [
            new LostLineBreakFieldReport(LostLineBreakField::ClosureRemark, 4, 1, 3, 2, 0, 0),
            new LostLineBreakFieldReport(LostLineBreakField::ClosureInternalRemark, 2, 0, 5, 4, 1, 0),
        ]);

        $totals = [$report->affectedRows(), $report->repairedRows()];

        self::assertSame([8, 6], $totals);
    }

    public function testReportsZeroRowsWithoutFields(): void
    {
        $report = new LostLineBreakImportReport(7, 'Closure', null, ImportSourceFileStatus::NotFound);

        $totals = [$report->affectedRows(), $report->repairedRows()];

        self::assertSame([0, 0], $totals);
    }
}
