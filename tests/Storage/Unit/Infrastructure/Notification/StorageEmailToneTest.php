<?php

declare(strict_types=1);

namespace App\Tests\Storage\Unit\Infrastructure\Notification;

use App\Storage\Infrastructure\Notification\StorageCapacityAlertNotification;
use App\Storage\Infrastructure\Notification\StorageDailyReportNotification;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The tone of the storage emails (#1991) follows the direction and the new level of the alert.
 */
final class StorageEmailToneTest extends TestCase
{
    /**
     * @param array<string, string> $parameters
     */
    #[DataProvider('alerts')]
    public function testTheAlertToneFollowsDirectionAndLevel(array $parameters, string $tone): void
    {
        self::assertSame($tone, StorageCapacityAlertNotification::emailTone($parameters));
    }

    /**
     * @return iterable<string, array{array<string, string>, string}>
     */
    public static function alerts(): iterable
    {
        yield 'back to normal' => [['direction' => 'resolved', 'to' => 'normal'], 'success'];
        yield 'went down' => [['direction' => 'deescalated', 'to' => 'notice'], 'info'];
        yield 'up to notice' => [['direction' => 'escalated', 'to' => 'notice'], 'info'];
        yield 'up to warning' => [['direction' => 'escalated', 'to' => 'warning'], 'warning'];
        yield 'up to critical' => [['direction' => 'escalated', 'to' => 'critical'], 'danger'];
        yield 'exceeded' => [['direction' => 'escalated', 'to' => 'exceeded'], 'danger'];
    }

    public function testTheDailyReportIsInformation(): void
    {
        self::assertSame('info', StorageDailyReportNotification::emailTone([]));
    }
}
