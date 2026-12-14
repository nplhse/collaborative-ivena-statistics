<?php

declare(strict_types=1);

namespace App\Tests\Import\Unit\Domain\Enum;

use App\Import\Domain\Enum\ImportRunStatus;
use App\Import\Domain\Enum\ImportStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ImportRunStatusTest extends TestCase
{
    #[DataProvider('isTerminalProvider')]
    public function testIsTerminal(ImportRunStatus $status, bool $expected): void
    {
        $isTerminal = $status->isTerminal();

        self::assertSame($expected, $isTerminal);
    }

    /**
     * @return iterable<string, array{ImportRunStatus, bool}>
     */
    public static function isTerminalProvider(): iterable
    {
        yield 'queued' => [ImportRunStatus::Queued, false];
        yield 'running' => [ImportRunStatus::Running, false];
        yield 'completed' => [ImportRunStatus::Completed, true];
        yield 'partial' => [ImportRunStatus::Partial, true];
        yield 'failed' => [ImportRunStatus::Failed, true];
        yield 'superseded' => [ImportRunStatus::Superseded, true];
    }

    public function testOnlyQueuedAndRunningAreOpen(): void
    {
        $open = ImportRunStatus::openStatuses();

        self::assertSame([ImportRunStatus::Queued, ImportRunStatus::Running], $open);
    }

    #[DataProvider('finalImportStatusProvider')]
    public function testFromFinalImportStatus(ImportStatus $importStatus, ImportRunStatus $expected): void
    {
        self::assertSame($expected, ImportRunStatus::fromImportStatus($importStatus));
    }

    /**
     * @return iterable<string, array{ImportStatus, ImportRunStatus}>
     */
    public static function finalImportStatusProvider(): iterable
    {
        yield 'completed' => [ImportStatus::COMPLETED, ImportRunStatus::Completed];
        yield 'partial' => [ImportStatus::PARTIAL, ImportRunStatus::Partial];
        yield 'failed' => [ImportStatus::FAILED, ImportRunStatus::Failed];
        yield 'cancelled' => [ImportStatus::CANCELLED, ImportRunStatus::Failed];
    }

    public function testOpenImportStatusIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        ImportRunStatus::fromImportStatus(ImportStatus::RUNNING);
    }
}
