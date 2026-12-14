<?php

declare(strict_types=1);

namespace App\Tests\Notification\Unit\Application\MessageHandler;

use App\Notification\Application\Definition\NotificationRegistry;
use App\Notification\Application\Message\ReconcileNotificationsMessage;
use App\Notification\Application\MessageHandler\ReconcileNotificationsMessageHandler;
use App\Notification\Application\Reconciliation\NotificationReconciliation;
use App\Shared\Infrastructure\Monitoring\JobRun\CurrentJobRun;
use App\Tests\Notification\Doubles\CountingResumer;
use App\Tests\Notification\Doubles\RecordingReconciler;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

final class ReconcileNotificationsMessageHandlerTest extends TestCase
{
    private RecordingReconciler $reconciler;

    private LockFactory $lockFactory;

    private BufferingLogger $logger;

    private CurrentJobRun $jobRun;

    protected function setUp(): void
    {
        $this->reconciler = new RecordingReconciler(published: 5);
        $this->lockFactory = new LockFactory(new InMemoryStore());
        $this->logger = new BufferingLogger();
        $this->jobRun = new CurrentJobRun();
        $this->jobRun->begin();
    }

    protected function tearDown(): void
    {
        // BufferingLogger prints entries nobody read when it is destroyed.
        $this->logger->cleanLogs();
    }

    public function testReconcilesTheLast24HoursAndResumesPendingDeliveries(): void
    {
        $this->handler()(new ReconcileNotificationsMessage());

        self::assertSame([['2026-10-21 12:00:00', '2026-10-22 12:00:00']], $this->reconciler->ranges);
        self::assertSame(['published' => 5, 'deliveries_resumed' => 4], $this->jobRun->metrics());
        self::assertSame(['notification.reconciliation.finished'], array_column($this->logger->cleanLogs(), 1));
    }

    public function testReleasesTheLockAfterTheRun(): void
    {
        $this->handler()(new ReconcileNotificationsMessage());

        self::assertTrue($this->lockFactory->createLock('notification-reconciliation')->acquire());
    }

    public function testSkipsWhileAnotherReconciliationHoldsTheLock(): void
    {
        $held = $this->lockFactory->createLock('notification-reconciliation');
        $held->acquire();

        $this->handler()(new ReconcileNotificationsMessage());

        self::assertSame([], $this->reconciler->ranges);
        self::assertSame('already_running', $this->jobRun->skipReason());
        self::assertSame(['notification.reconciliation.skipped'], array_column($this->logger->cleanLogs(), 1));
    }

    private function handler(): ReconcileNotificationsMessageHandler
    {
        $reconciliation = new NotificationReconciliation([$this->reconciler], new NotificationRegistry(), new MockClock('2026-10-22 12:00:00'), new CountingResumer(4));

        return new ReconcileNotificationsMessageHandler($reconciliation, $this->lockFactory, $this->logger, $this->jobRun);
    }
}
