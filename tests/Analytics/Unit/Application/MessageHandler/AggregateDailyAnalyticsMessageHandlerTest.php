<?php

declare(strict_types=1);

namespace App\Tests\Analytics\Unit\Application\MessageHandler;

use App\Analytics\Application\Contract\AnalyticsScheduledAggregationRunnerInterface;
use App\Analytics\Application\DTO\AnalyticsScheduledAggregationResult;
use App\Analytics\Application\Message\AggregateDailyAnalyticsMessage;
use App\Analytics\Application\MessageHandler\AggregateDailyAnalyticsMessageHandler;
use App\Shared\Infrastructure\Monitoring\JobRun\CurrentJobRun;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\SharedLockInterface;

final class AggregateDailyAnalyticsMessageHandlerTest extends TestCase
{
    private CurrentJobRun $jobRun;

    #[\Override]
    protected function setUp(): void
    {
        $this->jobRun = new CurrentJobRun();
        $this->jobRun->begin();
    }

    public function testRecordsTheMetricsOfTheScheduledAggregation(): void
    {
        $runner = $this->createStub(AnalyticsScheduledAggregationRunnerInterface::class);
        $runner->method('run')->willReturn(new AnalyticsScheduledAggregationResult(
            dates: ['2026-09-06', '2026-09-07'],
            daysProcessed: 2,
            totalRawRequests: 10,
            totalAggregateRows: 8,
            rawRowsDeleted: 3,
            monthsCounted: ['2026-08'],
        ));
        $handler = $this->handler($runner, $this->lockStub(acquired: true));

        $handler(new AggregateDailyAnalyticsMessage());

        self::assertSame(['days_processed' => 2, 'raw_requests' => 10, 'aggregate_rows' => 8, 'raw_rows_deleted' => 3, 'months_counted' => 1], $this->jobRun->metrics());
    }

    public function testReleasesTheLockAfterTheRun(): void
    {
        $runner = $this->createStub(AnalyticsScheduledAggregationRunnerInterface::class);
        $runner->method('run')->willReturn(new AnalyticsScheduledAggregationResult([], 0, 0, 0, 0));
        $lock = $this->createMock(SharedLockInterface::class);
        $lock->method('acquire')->willReturn(true);
        $lock->expects($this->once())->method('release');
        $handler = $this->handler($runner, $lock);

        $handler(new AggregateDailyAnalyticsMessage());
    }

    public function testSkipsWithoutRunningWhenTheLockIsTaken(): void
    {
        $runner = $this->createMock(AnalyticsScheduledAggregationRunnerInterface::class);
        $runner->expects($this->never())->method('run');
        $lock = $this->createMock(SharedLockInterface::class);
        $lock->method('acquire')->willReturn(false);
        $lock->expects($this->never())->method('release');
        $handler = $this->handler($runner, $lock);

        $handler(new AggregateDailyAnalyticsMessage());

        self::assertSame('already_running', $this->jobRun->skipReason());
    }

    public function testReleasesTheLockAndRethrowsWhenTheRunFails(): void
    {
        $runner = $this->createStub(AnalyticsScheduledAggregationRunnerInterface::class);
        $runner->method('run')->willThrowException(new \RuntimeException('Aggregation failed.'));
        $lock = $this->createMock(SharedLockInterface::class);
        $lock->method('acquire')->willReturn(true);
        $lock->expects($this->once())->method('release');
        $handler = $this->handler($runner, $lock);

        $this->expectExceptionObject(new \RuntimeException('Aggregation failed.'));

        $handler(new AggregateDailyAnalyticsMessage());
    }

    private function handler(AnalyticsScheduledAggregationRunnerInterface $runner, SharedLockInterface $lock): AggregateDailyAnalyticsMessageHandler
    {
        $lockFactory = $this->createStub(LockFactory::class);
        $lockFactory->method('createLock')->willReturn($lock);

        return new AggregateDailyAnalyticsMessageHandler($runner, $lockFactory, new NullLogger(), $this->jobRun);
    }

    private function lockStub(bool $acquired): SharedLockInterface
    {
        $lock = $this->createStub(SharedLockInterface::class);
        $lock->method('acquire')->willReturn($acquired);

        return $lock;
    }
}
