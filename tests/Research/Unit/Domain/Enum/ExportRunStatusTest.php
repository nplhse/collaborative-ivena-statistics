<?php

declare(strict_types=1);

namespace App\Tests\Research\Unit\Domain\Enum;

use App\Research\Domain\Enum\ExportRunStatus;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * How the state of an export run is shown, and which states hold the next release (ADR 045).
 */
#[CoversClass(ExportRunStatus::class)]
final class ExportRunStatusTest extends TestCase
{
    /**
     * @return iterable<string, array{ExportRunStatus, string}>
     */
    public static function badges(): iterable
    {
        yield 'queued' => [ExportRunStatus::Queued, 'blue'];
        yield 'running' => [ExportRunStatus::Running, 'blue'];
        yield 'available' => [ExportRunStatus::Available, 'green'];
        yield 'blocked' => [ExportRunStatus::Blocked, 'red'];
        yield 'failed' => [ExportRunStatus::Failed, 'red'];
        yield 'expired' => [ExportRunStatus::Expired, 'secondary'];
        yield 'cancelled' => [ExportRunStatus::Cancelled, 'secondary'];
    }

    /**
     * @return iterable<string, array{ExportRunStatus, bool}>
     */
    public static function pendingStates(): iterable
    {
        yield 'queued' => [ExportRunStatus::Queued, true];
        yield 'running' => [ExportRunStatus::Running, true];
        yield 'available' => [ExportRunStatus::Available, false];
        yield 'blocked' => [ExportRunStatus::Blocked, false];
        yield 'failed' => [ExportRunStatus::Failed, false];
        yield 'expired' => [ExportRunStatus::Expired, false];
        yield 'cancelled' => [ExportRunStatus::Cancelled, false];
    }

    #[DataProvider('badges')]
    public function testEveryStatusHasABadgeColour(ExportRunStatus $status, string $badgeVariant): void
    {
        $badge = $status->badgeVariant();

        self::assertSame($badgeVariant, $badge);
    }

    #[DataProvider('pendingStates')]
    public function testOnlyAQueuedOrRunningExportIsPending(ExportRunStatus $status, bool $pending): void
    {
        $isPending = $status->isPending();

        self::assertSame($pending, $isPending);
    }

    public function testTheLabelKeyIsNamedAfterTheStatus(): void
    {
        $labelKey = ExportRunStatus::Failed->labelKey();

        self::assertSame('data_request.export.status.failed', $labelKey);
    }
}
