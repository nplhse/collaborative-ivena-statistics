<?php

declare(strict_types=1);

namespace App\Statistics\Infrastructure\Scheduler;

use App\Shared\Infrastructure\Monitoring\JobRun\RecordedJobsInterface;
use App\Shared\Infrastructure\Scheduler\ScheduleContributionInterface;
use App\Statistics\Application\Message\RefreshStatisticsCaches;
use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\Scheduler\RecurringMessage;

/**
 * Nightly warming of the default statistics views and removal of expired cache entries (#3205).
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
            RecurringMessage::cron('10 1 * * *', new RunCommandMessage('cache:pool:prune'), self::TIMEZONE),
            RecurringMessage::cron('20 1 * * *', new RefreshStatisticsCaches(), self::TIMEZONE),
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
