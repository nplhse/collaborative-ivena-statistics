<?php

declare(strict_types=1);

namespace App\Shared\Application\Monitoring\Message;

/**
 * Scheduler job every 15 minutes (#2588, ADR 056): reports changes of the internal health checks to Sentry. Not
 * recorded in job_run, like the heartbeat, which runs at the same times.
 */
final readonly class WatchHealthMessage
{
}
