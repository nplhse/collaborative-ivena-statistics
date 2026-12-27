<?php

declare(strict_types=1);

namespace App\Allocation\Infrastructure\Scheduler;

use App\Allocation\Application\Message\DeleteUnusedReferringTermsMessage;
use App\Shared\Infrastructure\Monitoring\JobRun\RecordedJobsInterface;
use App\Shared\Infrastructure\Scheduler\ScheduleContributionInterface;
use Symfony\Component\Scheduler\RecurringMessage;

/**
 * Schedule and job_run names of this context's scheduler jobs (ADR 019).
 */
final readonly class AllocationScheduleContribution implements ScheduleContributionInterface, RecordedJobsInterface
{
    public const string REFERRING_TERM_CLEANUP_JOB = 'referring_term_cleanup';

    private const string TIMEZONE = 'Europe/Berlin';

    #[\Override]
    public function recurringMessages(): array
    {
        return [
            // Daily 05:50. The worker also runs the imports, so the job never deletes a term that an import is linking.
            RecurringMessage::cron('50 5 * * *', new DeleteUnusedReferringTermsMessage(), self::TIMEZONE),
        ];
    }

    #[\Override]
    public function recordedJobs(): array
    {
        return [
            DeleteUnusedReferringTermsMessage::class => self::REFERRING_TERM_CLEANUP_JOB,
        ];
    }
}
