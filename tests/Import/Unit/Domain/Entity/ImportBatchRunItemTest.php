<?php

declare(strict_types=1);

namespace App\Tests\Import\Unit\Domain\Entity;

use App\Import\Domain\Entity\ImportBatchRunItem;
use App\Import\Domain\Enum\ImportBatchRunItemStatus;
use App\Import\Domain\Enum\ImportRunStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

final class ImportBatchRunItemTest extends TestCase
{
    use ClockSensitiveTrait;

    public function testItemsMirrorTheOutcomeOfTheirRun(): void
    {
        $item = new ImportBatchRunItem(1);
        $at = new \DateTimeImmutable('2026-10-22 20:00:00');

        $item->markFinishedBy(ImportRunStatus::Partial, $at);

        self::assertSame(ImportBatchRunItemStatus::Partial, $item->getStatus());
        self::assertSame($at, $item->getFinishedAt());
    }

    public function testANewItemIsPendingWithoutAttempts(): void
    {
        $item = new ImportBatchRunItem(7, 'export-2026-03.csv');

        $state = [$item->getImportId(), $item->getImportName(), $item->getStatus(), $item->getAttemptCount(), $item->getStartedAt(), $item->getFinishedAt()];

        self::assertSame([7, 'export-2026-03.csv', ImportBatchRunItemStatus::Pending, 0, null, null], $state);
    }

    public function testMarkingAnItemRunningStartsANewAttempt(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-03-15 10:00:00'));
        $item = new ImportBatchRunItem(1);
        $item->markRunning();
        $item->markDispatchFailed('broker down');
        self::mockTime(new \DateTimeImmutable('2026-03-15 10:05:00'));

        $item->markRunning();

        self::assertSame(
            [ImportBatchRunItemStatus::Running, '2026-03-15 10:05:00', null, 2],
            [$item->getStatus(), $item->getStartedAt()?->format('Y-m-d H:i:s'), $item->getFinishedAt(), $item->getAttemptCount()],
        );
    }

    public function testMarkingAnItemQueuedClearsAnEarlierError(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-03-15 10:00:00'));
        $item = new ImportBatchRunItem(1);
        $item->markDispatchFailed('broker down');

        $item->markQueued();

        self::assertSame(
            [ImportBatchRunItemStatus::Queued, '2026-03-15 10:00:00', null],
            [$item->getStatus(), $item->getFinishedAt()?->format('Y-m-d H:i:s'), $item->getErrorMessage()],
        );
    }

    #[DataProvider('failedEndProvider')]
    public function testFailedEndsKeepTheirMessage(string $method, ImportBatchRunItemStatus $expected): void
    {
        self::mockTime(new \DateTimeImmutable('2026-03-15 10:00:00'));
        $item = new ImportBatchRunItem(1);

        $item->{$method}('file missing');

        self::assertSame(
            [$expected, '2026-03-15 10:00:00', 'file missing'],
            [$item->getStatus(), $item->getFinishedAt()?->format('Y-m-d H:i:s'), $item->getErrorMessage()],
        );
    }

    /**
     * @return iterable<string, array{string, ImportBatchRunItemStatus}>
     */
    public static function failedEndProvider(): iterable
    {
        yield 'dispatch failed' => ['markDispatchFailed', ImportBatchRunItemStatus::DispatchFailed];
        yield 'skipped' => ['markSkipped', ImportBatchRunItemStatus::Skipped];
    }

    public function testMarkingAnItemSupersededFinishesItNow(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-03-15 10:00:00'));
        $item = new ImportBatchRunItem(1);

        $item->markSuperseded();

        self::assertSame(
            [ImportBatchRunItemStatus::Superseded, '2026-03-15 10:00:00'],
            [$item->getStatus(), $item->getFinishedAt()?->format('Y-m-d H:i:s')],
        );
    }

    public function testANonTerminalRunStatusCannotFinishAnItem(): void
    {
        $item = new ImportBatchRunItem(1);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('Run status "running" is not terminal.');

        $item->markFinishedBy(ImportRunStatus::Running, new \DateTimeImmutable('2026-03-15 10:00:00'));
    }
}
