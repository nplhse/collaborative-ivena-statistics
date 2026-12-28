<?php

declare(strict_types=1);

namespace App\Analytics\Application\MessageHandler;

use App\Analytics\Application\Contract\AnalyticsScheduledAggregationRunnerInterface;
use App\Analytics\Application\Message\AggregateDailyAnalyticsMessage;
use App\Shared\Application\JobRun\CurrentJobRunInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class AggregateDailyAnalyticsMessageHandler
{
    private const string LOCK_KEY = 'analytics-scheduled-aggregation';

    public function __construct(
        private AnalyticsScheduledAggregationRunnerInterface $scheduledAggregationService,
        private LockFactory $lockFactory,
        private LoggerInterface $logger,
        private CurrentJobRunInterface $jobRun,
    ) {
    }

    public function __invoke(AggregateDailyAnalyticsMessage $message): void
    {
        $lock = $this->lockFactory->createLock(self::LOCK_KEY);

        if (!$lock->acquire()) {
            $this->jobRun->markSkipped('already_running');
            $this->logger->info('Scheduled analytics aggregation skipped: another run is already in progress.', [
                'lock_key' => self::LOCK_KEY,
                'message' => $message::class,
            ]);

            return;
        }

        try {
            $this->logger->info('Scheduled analytics aggregation started.', [
                'message' => $message::class,
            ]);

            $result = $this->scheduledAggregationService->run();
            $this->jobRun->addMetrics([
                'days_processed' => $result->daysProcessed,
                'raw_requests' => $result->totalRawRequests,
                'aggregate_rows' => $result->totalAggregateRows,
                'raw_rows_deleted' => $result->rawRowsDeleted,
                'months_counted' => \count($result->monthsCounted),
            ]);

            $this->logger->info('Scheduled analytics aggregation finished successfully.', [
                'dates' => $result->dates,
                'days_processed' => $result->daysProcessed,
                'raw_requests' => $result->totalRawRequests,
                'aggregate_rows' => $result->totalAggregateRows,
                'raw_rows_deleted' => $result->rawRowsDeleted,
                'months_counted' => $result->monthsCounted,
            ]);
        } catch (\Throwable $exception) {
            $this->logger->error('Scheduled analytics aggregation failed.', [
                'exception' => $exception,
                'message' => $exception->getMessage(),
            ]);

            throw $exception;
        } finally {
            $lock->release();
        }
    }
}
