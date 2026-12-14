<?php

declare(strict_types=1);

namespace App\Statistics\Infrastructure\Scheduler;

use App\Shared\Infrastructure\Monitoring\JobRun\RecordedJobsInterface;
use App\Shared\Infrastructure\Scheduler\ScheduleContributionInterface;
use App\Statistics\Application\Message\CheckOverviewMaterializedViews;
use Symfony\Component\Scheduler\RecurringMessage;

/**
 * Daily check that the overview materialized views match the projection (#578, ADR 019).
 *
 * @psalm-suppress UnusedClass Tagged via ScheduleContributionInterface and RecordedJobsInterface.
 */
final readonly class MaterializedViewScheduleContribution implements ScheduleContributionInterface, RecordedJobsInterface
{
    public const string JOB = 'statistics_mv_consistency';

    private const string TIMEZONE = 'Europe/Berlin';

    #[\Override]
    public function recurringMessages(): array
    {
        return [
            RecurringMessage::cron('20 4 * * *', new CheckOverviewMaterializedViews(), self::TIMEZONE),
        ];
    }

    #[\Override]
    public function recordedJobs(): array
    {
        return [
            CheckOverviewMaterializedViews::class => self::JOB,
        ];
    }
}
