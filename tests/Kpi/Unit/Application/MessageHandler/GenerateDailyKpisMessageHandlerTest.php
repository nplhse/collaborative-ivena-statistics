<?php

declare(strict_types=1);

namespace App\Tests\Kpi\Unit\Application\MessageHandler;

use App\Kpi\Application\Contract\KpiScheduledAggregationRunnerInterface;
use App\Kpi\Application\DTO\KpiScheduledAggregationResult;
use App\Kpi\Application\Message\GenerateDailyKpisMessage;
use App\Kpi\Application\MessageHandler\GenerateDailyKpisMessageHandler;
use App\Shared\Infrastructure\Monitoring\JobRun\CurrentJobRun;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\SharedLockInterface;

final class GenerateDailyKpisMessageHandlerTest extends TestCase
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
        $runner = $this->createStub(KpiScheduledAggregationRunnerInterface::class);
        $runner->method('run')->willReturn(new KpiScheduledAggregationResult(
            dates: ['2026-06-02', '2026-06-03'],
            daysProcessed: 2,
            totalRows: 3,
            daysWithData: 1,
        ));
        $handler = $this->handler($runner, $this->lockStub(acquired: true));

        $handler(new GenerateDailyKpisMessage());

        self::assertSame(['days_processed' => 2, 'days_with_data' => 1, 'rows' => 3], $this->jobRun->metrics());
    }

    public function testReleasesTheLockAfterTheRun(): void
    {
        $runner = $this->createStub(KpiScheduledAggregationRunnerInterface::class);
        $runner->method('run')->willReturn(new KpiScheduledAggregationResult([], 0, 0, 0));
        $lock = $this->createMock(SharedLockInterface::class);
        $lock->method('acquire')->willReturn(true);
        $lock->expects($this->once())->method('release');
        $handler = $this->handler($runner, $lock);

        $handler(new GenerateDailyKpisMessage());
    }

    public function testSkipsWithoutRunningWhenTheLockIsTaken(): void
    {
        $runner = $this->createMock(KpiScheduledAggregationRunnerInterface::class);
        $runner->expects($this->never())->method('run');
        $lock = $this->createMock(SharedLockInterface::class);
        $lock->method('acquire')->willReturn(false);
        $lock->expects($this->never())->method('release');
        $handler = $this->handler($runner, $lock);

        $handler(new GenerateDailyKpisMessage());

        self::assertSame('already_running', $this->jobRun->skipReason());
    }

    public function testReleasesTheLockAndRethrowsWhenTheRunFails(): void
    {
        $runner = $this->createStub(KpiScheduledAggregationRunnerInterface::class);
        $runner->method('run')->willThrowException(new \RuntimeException('Aggregation failed.'));
        $lock = $this->createMock(SharedLockInterface::class);
        $lock->method('acquire')->willReturn(true);
        $lock->expects($this->once())->method('release');
        $handler = $this->handler($runner, $lock);

        $this->expectExceptionObject(new \RuntimeException('Aggregation failed.'));

        $handler(new GenerateDailyKpisMessage());
    }

    private function handler(KpiScheduledAggregationRunnerInterface $runner, SharedLockInterface $lock): GenerateDailyKpisMessageHandler
    {
        $lockFactory = $this->createStub(LockFactory::class);
        $lockFactory->method('createLock')->willReturn($lock);

        return new GenerateDailyKpisMessageHandler($runner, $lockFactory, new NullLogger(), $this->jobRun);
    }

    private function lockStub(bool $acquired): SharedLockInterface
    {
        $lock = $this->createStub(SharedLockInterface::class);
        $lock->method('acquire')->willReturn($acquired);

        return $lock;
    }
}
