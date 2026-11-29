<?php

declare(strict_types=1);

namespace App\Tests\Notification\Unit\Application\Snapshot;

use App\Notification\Application\Inbox\ClaimedToast;
use App\Notification\Application\Snapshot\NotificationSnapshot;
use App\Notification\Domain\Enum\NotificationPriority;
use App\Tests\Support\Notification\InboxEntries;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NotificationSnapshotTest extends TestCase
{
    #[DataProvider('knownVersions')]
    public function testIsUnchangedOnlyForTheSameVersionWithoutToasts(NotificationSnapshot $snapshot, ?int $knownVersion, bool $expected): void
    {
        self::assertSame($expected, $snapshot->isUnchangedSince($knownVersion));
    }

    /**
     * @return iterable<string, array{NotificationSnapshot, ?int, bool}>
     */
    public static function knownVersions(): iterable
    {
        $toast = new ClaimedToast(InboxEntries::entry(1), NotificationPriority::Normal, 'test.toast');

        yield 'same version' => [new NotificationSnapshot(4, 1), 4, true];
        yield 'older version' => [new NotificationSnapshot(4, 1), 3, false];
        yield 'no known version' => [new NotificationSnapshot(0, 0), null, false];
        yield 'same version with a toast' => [new NotificationSnapshot(4, 1, [$toast]), 4, false];
    }
}
