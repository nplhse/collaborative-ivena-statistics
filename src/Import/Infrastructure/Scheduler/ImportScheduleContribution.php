<?php

declare(strict_types=1);

namespace App\Import\Infrastructure\Scheduler;

use App\Import\Application\Message\CheckImportCyclesMessage;
use App\Import\Application\Message\DeleteExpiredImportRawDataMessage;
use App\Import\Application\Message\PurgePendingImportUploadsMessage;
use App\Shared\Infrastructure\Monitoring\JobRun\RecordedJobsInterface;
use App\Shared\Infrastructure\Scheduler\ScheduleContributionInterface;
use Symfony\Component\Scheduler\RecurringMessage;

/**
 * Schedule and job_run names of this context's scheduler jobs (ADR 019).
 *
 * @psalm-suppress UnusedClass Tagged via ScheduleContributionInterface and RecordedJobsInterface.
 */
final readonly class ImportScheduleContribution implements ScheduleContributionInterface, RecordedJobsInterface
{
    public const string PENDING_UPLOAD_PURGE_JOB = 'import_pending_upload_purge';

    public const string CYCLE_CHECK_JOB = 'import_cycle_check';

    public const string RAW_DATA_RETENTION_JOB = 'import_raw_data_retention';

    private const string TIMEZONE = 'Europe/Berlin';

    #[\Override]
    public function recurringMessages(): array
    {
        return [
            // Hourly at :25.
            RecurringMessage::cron('25 * * * *', new PurgePendingImportUploadsMessage(), self::TIMEZONE),
            // Daily at 06:15, before the working day.
            RecurringMessage::cron('15 6 * * *', new CheckImportCyclesMessage(), self::TIMEZONE),
            // Daily at 04:45; skips while the switch is off (#1574).
            RecurringMessage::cron('45 4 * * *', new DeleteExpiredImportRawDataMessage(), self::TIMEZONE),
        ];
    }

    #[\Override]
    public function recordedJobs(): array
    {
        return [
            PurgePendingImportUploadsMessage::class => self::PENDING_UPLOAD_PURGE_JOB,
            CheckImportCyclesMessage::class => self::CYCLE_CHECK_JOB,
            DeleteExpiredImportRawDataMessage::class => self::RAW_DATA_RETENTION_JOB,
        ];
    }
}
