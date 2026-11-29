<?php

declare(strict_types=1);

namespace App\Tests\Encounter\Unit\Infrastructure\Scheduler;

use App\Encounter\Application\Message\CleanUpEncountersMessage;
use App\Encounter\Application\Message\DeleteExpiredEncounterSourceFilesMessage;
use App\Encounter\Infrastructure\Scheduler\EncounterScheduleContribution;
use PHPUnit\Framework\TestCase;

/**
 * Schedule and job_run names of the Encounter scheduler jobs (ADR 019).
 */
final class EncounterScheduleContributionTest extends TestCase
{
    public function testTheSourceFileRetentionRunsDailyAt0310(): void
    {
        $contribution = new EncounterScheduleContribution();

        $recurring = $contribution->recurringMessages()[0];

        self::assertSame('10 3 * * *', (string) $recurring->getTrigger());
    }

    public function testBothJobsAreRecordedUnderTheirJobRunNames(): void
    {
        $contribution = new EncounterScheduleContribution();

        $jobs = $contribution->recordedJobs();

        self::assertSame([
            DeleteExpiredEncounterSourceFilesMessage::class => 'encounter_source_file_retention',
            CleanUpEncountersMessage::class => EncounterScheduleContribution::JOB_CLEANUP,
        ], $jobs);
    }
}
