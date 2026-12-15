<?php

declare(strict_types=1);

namespace App\Tests\Notification\Unit\Application\Reconciliation;

use App\Notification\Application\Contract\NotificationReconcilerInterface;
use App\Notification\Application\Definition\NotificationRegistry;
use App\Notification\Application\Reconciliation\NotificationReconciliation;
use App\Tests\Notification\Doubles\CountingResumer;
use App\Tests\Notification\Doubles\RecordingReconciler;
use App\Tests\Support\Notification\Type\InAppTestNotification;
use App\Tests\Support\Notification\Type\ToastTestNotification;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

/**
 * The clock stands at 2026-10-22 12:00:00 UTC; both registered test types keep their deduplication keys for
 * seven days, so a catch-up may start at 2026-10-15 12:00:00 at the earliest.
 */
final class NotificationReconciliationTest extends TestCase
{
    public function testRecentRunSumsWhatEveryReconcilerPublished(): void
    {
        $reconciliation = $this->reconciliation([new RecordingReconciler(2), new RecordingReconciler(3)]);

        $published = $reconciliation->reconcileRecent();

        self::assertSame(5, $published);
    }

    public function testRecentRunAsksEveryReconcilerForTheLast24Hours(): void
    {
        $first = new RecordingReconciler(0);
        $second = new RecordingReconciler(0);

        $this->reconciliation([$first, $second])->reconcileRecent();

        self::assertSame([['2026-10-21 12:00:00', '2026-10-22 12:00:00']], $first->ranges);
        self::assertSame($first->ranges, $second->ranges);
    }

    public function testRejectsEmptyRanges(): void
    {
        $reconciliation = $this->reconciliation([]);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('must be before its end');

        $reconciliation->reconcile($this->utc('2026-10-22 10:00:00'), $this->utc('2026-10-22 10:00:00'));
    }

    public function testTheEarliestStartIsTheShortestDeduplicationPeriodBack(): void
    {
        $reconciliation = $this->reconciliation([]);

        $earliest = $reconciliation->earliestAllowedStart();

        self::assertSame('2026-10-15 12:00:00', $earliest->format('Y-m-d H:i:s'));
    }

    public function testARangeStartingAtTheEarliestStartIsAllowed(): void
    {
        $reconciler = new RecordingReconciler(1);

        $published = $this->reconciliation([$reconciler])->reconcile($this->utc('2026-10-15 12:00:00'), $this->utc('2026-10-16 12:00:00'));

        self::assertSame(1, $published);
    }

    public function testRejectsRangesStartingBeforeTheEarliestStart(): void
    {
        $reconciliation = $this->reconciliation([new RecordingReconciler(0)]);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('may not start before 2026-10-15 12:00:00');

        $reconciliation->reconcile($this->utc('2026-10-15 11:59:59'), $this->utc('2026-10-16 12:00:00'));
    }

    public function testWithoutRegisteredTypesOnlyTheRegularWindowIsAllowed(): void
    {
        $reconciliation = new NotificationReconciliation([], new NotificationRegistry(), new MockClock('2026-10-22 12:00:00'), new CountingResumer(0));

        $earliest = $reconciliation->earliestAllowedStart();

        self::assertSame('2026-10-21 12:00:00', $earliest->format('Y-m-d H:i:s'));
    }

    public function testPendingDeliveriesAreResumedOutsideAnyRange(): void
    {
        $reconciliation = $this->reconciliation([]);

        $resumed = $reconciliation->resumePendingDeliveries();

        self::assertSame(4, $resumed);
    }

    /**
     * @param list<NotificationReconcilerInterface> $reconcilers
     */
    private function reconciliation(array $reconcilers): NotificationReconciliation
    {
        return new NotificationReconciliation(
            $reconcilers,
            new NotificationRegistry(['test.in_app' => InAppTestNotification::class, 'test.toast' => ToastTestNotification::class]),
            new MockClock('2026-10-22 12:00:00'),
            new CountingResumer(4),
        );
    }

    private function utc(string $time): \DateTimeImmutable
    {
        return new \DateTimeImmutable($time, new \DateTimeZone('UTC'));
    }
}
