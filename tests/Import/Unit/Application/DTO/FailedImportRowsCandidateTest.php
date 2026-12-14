<?php

declare(strict_types=1);

namespace App\Tests\Import\Unit\Application\DTO;

use App\Import\Application\DTO\FailedImportRowsAction;
use App\Import\Application\DTO\FailedImportRowsCandidate;
use App\Import\Domain\Enum\ImportRunReasonCode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FailedImportRowsCandidateTest extends TestCase
{
    #[DataProvider('actionProvider')]
    public function testTheActionFollowsRowsLastReasonAndSourceFile(int $allocations, int $closureIntervals, ?ImportRunReasonCode $lastReason, bool $sourceFilePresent, FailedImportRowsAction $expected): void
    {
        $candidate = new FailedImportRowsCandidate(
            importId: 1,
            hospitalName: 'Test Hospital',
            periodStart: null,
            periodEnd: null,
            allocations: $allocations,
            closureIntervals: $closureIntervals,
            projectionRows: $allocations,
            replacedRows: 0,
            sourceFilePresent: $sourceFilePresent,
            lastReasonCode: $lastReason,
            hospitalLeavesStatistics: false,
            importsToReprocess: [],
        );

        self::assertSame($expected, $candidate->action());
    }

    /**
     * @return iterable<string, array{int, int, ?ImportRunReasonCode, bool, FailedImportRowsAction}>
     */
    public static function actionProvider(): iterable
    {
        // Listed only because it replaced rows of older imports; the reason and the file do not matter then.
        yield 'no rows' => [0, 0, ImportRunReasonCode::FileNotFound, false, FailedImportRowsAction::NoRows];
        yield 'allocations, run failed before processing' => [3, 0, ImportRunReasonCode::FileNotFound, true, FailedImportRowsAction::KeepLastSuccessfulRun];
        yield 'closures, run failed while processing' => [0, 2, ImportRunReasonCode::ProcessingError, true, FailedImportRowsAction::Discard];
        yield 'no reason recorded' => [3, 0, null, true, FailedImportRowsAction::Discard];
        yield 'source file missing' => [3, 0, ImportRunReasonCode::ProcessingError, false, FailedImportRowsAction::KeepSourceMissing];
    }
}
