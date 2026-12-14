<?php

declare(strict_types=1);

namespace App\Tests\Notification\Unit\Application\MessageHandler;

use App\Notification\Application\Message\CleanUpNotificationsMessage;
use App\Notification\Application\MessageHandler\CleanUpNotificationsMessageHandler;
use App\Notification\Application\Retention\NotificationRetentionResult;
use App\Shared\Infrastructure\Monitoring\JobRun\CurrentJobRun;
use App\Tests\Notification\Doubles\CountingRetention;
use PHPUnit\Framework\TestCase;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

final class CleanUpNotificationsMessageHandlerTest extends TestCase
{
    private CountingRetention $retention;

    private LockFactory $lockFactory;

    private BufferingLogger $logger;

    private CurrentJobRun $jobRun;

    protected function setUp(): void
    {
        $this->retention = new CountingRetention(new NotificationRetentionResult(deletedNotifications: 3, deletedDeduplicationKeys: 2, correctedRecipients: 1));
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

    public function testRunsTheRetentionAndReportsItsCounters(): void
    {
        $this->handler()(new CleanUpNotificationsMessage());

        self::assertSame(1, $this->retention->runs);
        self::assertSame(['deleted_notifications' => 3, 'deleted_deduplication_keys' => 2, 'corrected_recipients' => 1], $this->jobRun->metrics());
        self::assertSame(['notification.retention.finished'], array_column($this->logger->cleanLogs(), 1));
    }

    public function testReleasesTheLockAfterTheRun(): void
    {
        $this->handler()(new CleanUpNotificationsMessage());

        self::assertTrue($this->lockFactory->createLock('notification-retention')->acquire());
    }

    public function testSkipsWhileAnotherRunHoldsTheLock(): void
    {
        $held = $this->lockFactory->createLock('notification-retention');
        $held->acquire();

        $this->handler()(new CleanUpNotificationsMessage());

        self::assertSame(0, $this->retention->runs);
        self::assertSame('already_running', $this->jobRun->skipReason());
        self::assertSame(['notification.retention.skipped'], array_column($this->logger->cleanLogs(), 1));
    }

    private function handler(): CleanUpNotificationsMessageHandler
    {
        return new CleanUpNotificationsMessageHandler($this->retention, $this->lockFactory, $this->logger, $this->jobRun);
    }
}
