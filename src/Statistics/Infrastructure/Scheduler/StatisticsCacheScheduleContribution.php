<?php

declare(strict_types=1);

namespace App\Statistics\Infrastructure\Scheduler;

use App\Shared\Infrastructure\Monitoring\JobRun\RecordedJobsInterface;
use App\Shared\Infrastructure\Scheduler\ScheduleContributionInterface;
use App\Statistics\Application\Message\RefreshStatisticsCaches;
use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\Scheduler\RecurringMessage;

/**
 * Warming of the default statistics views and removal of expired cache entries on the first day of a month (#3205).
 * On that day the period "last 12 months" starts one month later. In between, only an import or a deploy makes the
 * results outdated, and both warm the views themselves.
 */
final readonly class StatisticsCacheScheduleContribution implements ScheduleContributionInterface, RecordedJobsInterface
{
    public const string JOB = 'statistics_cache_refresh';

    private const string TIMEZONE = 'Europe/Berlin';

    #[\Override]
    public function recurringMessages(): array
    {
        return [
            // Filesystem pools delete an expired entry only when it is read again, and nobody reads the entries of an
            // older projection version. Not a recorded job.
            RecurringMessage::cron('10 1 1 * *', new RunCommandMessage('cache:pool:prune'), self::TIMEZONE),
            RecurringMessage::cron('20 1 1 * *', new RefreshStatisticsCaches(), self::TIMEZONE),
        ];
    }

    #[\Override]
    public function recordedJobs(): array
    {
        return [
            RefreshStatisticsCaches::class => self::JOB,
        ];
    }
}
