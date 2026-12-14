<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Scheduler;

use App\Shared\Application\Audit\Message\EraseExpiredAuditConnectionDataMessage;
use App\Shared\Infrastructure\Monitoring\JobRun\RecordedJobsInterface;
use Symfony\Component\Scheduler\RecurringMessage;

/**
 * Schedule and job_run names of the audit log jobs (ADR 019).
 *
 * @psalm-suppress UnusedClass Tagged via ScheduleContributionInterface and RecordedJobsInterface.
 */
final readonly class AuditScheduleContribution implements ScheduleContributionInterface, RecordedJobsInterface
{
    public const string CONNECTION_DATA_RETENTION_JOB = 'audit_connection_data_retention';

    private const string TIMEZONE = 'Europe/Berlin';

    #[\Override]
    public function recurringMessages(): array
    {
        return [
            // Daily 04:35.
            RecurringMessage::cron('35 4 * * *', new EraseExpiredAuditConnectionDataMessage(), self::TIMEZONE),
        ];
    }

    #[\Override]
    public function recordedJobs(): array
    {
        return [
            EraseExpiredAuditConnectionDataMessage::class => self::CONNECTION_DATA_RETENTION_JOB,
        ];
    }
}
