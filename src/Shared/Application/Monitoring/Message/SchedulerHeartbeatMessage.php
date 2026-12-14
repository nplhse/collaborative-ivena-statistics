<?php

declare(strict_types=1);

namespace App\Shared\Application\Monitoring\Message;

/**
 * Scheduler job every 15 minutes (#974): tells Sentry's cron monitor that the scheduler and the worker that consumes
 * its messages are alive. Not recorded in job_run, which would gain 96 rows a day without a question they answer.
 */
final readonly class SchedulerHeartbeatMessage
{
}
