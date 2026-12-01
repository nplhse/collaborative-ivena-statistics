<?php

declare(strict_types=1);

namespace App\Tests\Import\Unit\Infrastructure\Notification;

use App\Import\Infrastructure\Notification\AdminImportFailedNotification;
use App\Import\Infrastructure\Notification\ImportBatchFailedNotification;
use App\Import\Infrastructure\Notification\ImportBatchFinishedNotification;
use App\Import\Infrastructure\Notification\ImportBulkDeletedNotification;
use App\Import\Infrastructure\Notification\ImportBulkDeleteFailedNotification;
use App\Import\Infrastructure\Notification\ImportCompletedNotification;
use App\Import\Infrastructure\Notification\ImportFailedNotification;
use App\Notification\Application\Definition\AppNotification;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The tone of the import emails (#1991).
 */
final class ImportEmailToneTest extends TestCase
{
    /**
     * @param class-string<AppNotification> $class
     * @param array<string, int>            $parameters
     */
    #[DataProvider('tones')]
    public function testTheToneFollowsTheOutcome(string $class, array $parameters, string $tone): void
    {
        self::assertSame($tone, $class::emailTone($parameters));
    }

    /**
     * @return iterable<string, array{class-string<AppNotification>, array<string, int>, string}>
     */
    public static function tones(): iterable
    {
        yield 'completed, all rows' => [ImportCompletedNotification::class, ['rowsRejected' => 0], 'success'];
        yield 'completed, rows rejected' => [ImportCompletedNotification::class, ['rowsRejected' => 3], 'warning'];
        yield 'failed' => [ImportFailedNotification::class, [], 'danger'];
        yield 'failed, for admins' => [AdminImportFailedNotification::class, [], 'danger'];
        yield 'batch finished' => [ImportBatchFinishedNotification::class, [], 'success'];
        yield 'batch with failures' => [ImportBatchFailedNotification::class, [], 'warning'];
        yield 'bulk deleted' => [ImportBulkDeletedNotification::class, [], 'success'];
        yield 'bulk delete with failures' => [ImportBulkDeleteFailedNotification::class, [], 'warning'];
    }
}
