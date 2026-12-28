<?php

declare(strict_types=1);

namespace App\Tests\Shared\Unit\Infrastructure\Scheduler;

use App\Shared\Application\Monitoring\Message\CleanUpMonitoringMessage;
use App\Shared\Application\Monitoring\Message\SampleMessengerQueuesMessage;
use App\Shared\Infrastructure\Scheduler\MonitoringScheduleContribution;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Scheduler\RecurringMessage;

final class MonitoringScheduleContributionTest extends TestCase
{
    public function testBothJobsAreRecorded(): void
    {
        $contribution = new MonitoringScheduleContribution();

        $jobs = $contribution->recordedJobs();

        self::assertSame(
            [SampleMessengerQueuesMessage::class => 'messenger_queue_sample', CleanUpMonitoringMessage::class => 'monitoring_retention'],
            $jobs,
        );
    }

    public function testBothJobsTheHeartbeatAndTheHealthWatchAreScheduled(): void
    {
        $contribution = new MonitoringScheduleContribution();

        $recurringMessages = $contribution->recurringMessages();

        self::assertSame(
            ['5 * * * *', '50 3 * * *', '*/15 * * * *', '*/15 * * * *'],
            array_map(static fn (RecurringMessage $recurring): string => (string) $recurring->getTrigger(), $recurringMessages),
        );
    }
}
