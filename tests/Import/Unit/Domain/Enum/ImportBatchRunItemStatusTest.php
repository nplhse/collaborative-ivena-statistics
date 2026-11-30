<?php

declare(strict_types=1);

namespace App\Tests\Import\Unit\Domain\Enum;

use App\Import\Domain\Enum\ImportBatchRunItemStatus;
use App\Import\Domain\Enum\ImportRunStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ImportBatchRunItemStatusTest extends TestCase
{
    #[DataProvider('terminalRunStatusProvider')]
    public function testItemStatusMirrorsATerminalRunStatus(ImportRunStatus $runStatus, ImportBatchRunItemStatus $expected): void
    {
        $status = ImportBatchRunItemStatus::fromRunStatus($runStatus);

        self::assertSame($expected, $status);
    }

    /**
     * @return iterable<string, array{ImportRunStatus, ImportBatchRunItemStatus}>
     */
    public static function terminalRunStatusProvider(): iterable
    {
        yield 'completed' => [ImportRunStatus::Completed, ImportBatchRunItemStatus::Completed];
        yield 'partial' => [ImportRunStatus::Partial, ImportBatchRunItemStatus::Partial];
        yield 'failed' => [ImportRunStatus::Failed, ImportBatchRunItemStatus::Failed];
        yield 'superseded' => [ImportRunStatus::Superseded, ImportBatchRunItemStatus::Superseded];
    }

    #[DataProvider('openRunStatusProvider')]
    public function testOpenRunStatusesHaveNoItemOutcome(ImportRunStatus $runStatus): void
    {
        $this->expectException(\InvalidArgumentException::class);

        ImportBatchRunItemStatus::fromRunStatus($runStatus);
    }

    /**
     * @return iterable<string, array{ImportRunStatus}>
     */
    public static function openRunStatusProvider(): iterable
    {
        yield 'queued' => [ImportRunStatus::Queued];
        yield 'running' => [ImportRunStatus::Running];
    }
}
