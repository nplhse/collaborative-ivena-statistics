<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Scheduler;

use App\Shared\Application\Monitoring\Message\CleanUpMonitoringMessage;
use App\Shared\Application\Monitoring\Message\SampleMessengerQueuesMessage;
use App\Shared\Application\Monitoring\Message\SchedulerHeartbeatMessage;
use App\Shared\Application\Monitoring\Message\WatchHealthMessage;
use App\Shared\Infrastructure\Monitoring\JobRun\RecordedJobsInterface;
use App\Shared\Infrastructure\Monitoring\Sentry\SchedulerHeartbeatMessageHandler;
use Symfony\Component\Scheduler\RecurringMessage;

/**
 * Schedule and job_run names of the monitoring jobs (ADR 019), the Sentry scheduler heartbeat (#974) and the health
 * watch (#2588).
 *
 * @psalm-suppress UnusedClass Tagged via ScheduleContributionInterface and RecordedJobsInterface.
 */
final readonly class MonitoringScheduleContribution implements ScheduleContributionInterface, RecordedJobsInterface
{
    public const string JOB_QUEUE_SAMPLE = 'messenger_queue_sample';
    public const string JOB_RETENTION = 'monitoring_retention';

    private const string TIMEZONE = 'Europe/Berlin';

    #[\Override]
    public function recurringMessages(): array
    {
        return [
            RecurringMessage::cron('5 * * * *', new SampleMessengerQueuesMessage()),
            RecurringMessage::cron('50 3 * * *', new CleanUpMonitoringMessage(), self::TIMEZONE),
            // The Sentry cron monitor (#974); in UTC like the monitor's schedule. Not a recorded job.
            RecurringMessage::cron(SchedulerHeartbeatMessageHandler::SCHEDULE, new SchedulerHeartbeatMessage(), 'UTC'),
            // Reports changes of the internal health checks to Sentry (#2588). Not a recorded job.
            RecurringMessage::cron(SchedulerHeartbeatMessageHandler::SCHEDULE, new WatchHealthMessage(), 'UTC'),
        ];
    }

    #[\Override]
    public function recordedJobs(): array
    {
        return [
            SampleMessengerQueuesMessage::class => self::JOB_QUEUE_SAMPLE,
            CleanUpMonitoringMessage::class => self::JOB_RETENTION,
        ];
    }
}
