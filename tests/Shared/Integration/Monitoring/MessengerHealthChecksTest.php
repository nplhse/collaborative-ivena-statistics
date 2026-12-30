<?php

declare(strict_types=1);

namespace App\Tests\Shared\Integration\Monitoring;

use App\Shared\Application\Health\HealthCheckContributorInterface;
use App\Shared\Application\Health\HealthCheckService;
use App\Shared\Application\Health\HealthCheckStatus;
use App\Shared\Infrastructure\Monitoring\Health\MessengerBacklogHealthCheck;
use App\Shared\Infrastructure\Monitoring\Health\MessengerHealthQuery;
use App\Shared\Infrastructure\Monitoring\Health\MessengerHealthSettings;
use App\Shared\Infrastructure\Monitoring\Health\MessengerRetryHealthCheck;
use App\Shared\Infrastructure\Monitoring\Health\MessengerStalledHealthCheck;
use App\Shared\Infrastructure\Monitoring\Health\ScheduledJobsHealthCheck;
use App\Shared\Infrastructure\Monitoring\JobRun\JobRunThresholdConfig;
use App\Shared\Infrastructure\Monitoring\Messenger\MessengerQueueAccess;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class MessengerHealthChecksTest extends KernelTestCase
{
    private const string NOW = '2026-10-26 12:00:00';

    protected function setUp(): void
    {
        parent::setUp();
        // The test database was migrated on the real clock; put the last migration well before NOW and the run logs.
        $this->migratedAt('-90 days');
    }

    public function testAnEmptyQueueHasNoBacklog(): void
    {
        $check = $this->backlog();

        $outcome = $this->outcome($check);

        self::assertSame([HealthCheckStatus::Healthy, 'ok'], $outcome);
    }

    public function testDelayedMessagesAndTheFailureQueueDoNotCountAsBacklog(): void
    {
        $this->queued('low', '-20 minutes');
        $this->queued('mail', '-3 hours', availableAt: '+5 minutes');
        $this->queued('failed', '-2 days');

        $outcome = $this->outcome($this->backlog());

        self::assertSame([HealthCheckStatus::Healthy, 'ok'], $outcome);
    }

    public function testABacklogOverTheWarningLimitIsDegraded(): void
    {
        $this->queued('low', '-20 minutes');
        $this->queued('mail', '-3 hours', availableAt: '+5 minutes');
        $this->queued('failed', '-2 days');
        $this->queued('high', '-45 minutes');

        $outcome = $this->outcome($this->backlog());

        self::assertSame([HealthCheckStatus::Degraded, 'oldest message waits 45 min (high)'], $outcome);
    }

    public function testABacklogOverTheCriticalLimitIsUnhealthy(): void
    {
        $this->queued('low', '-20 minutes');
        $this->queued('mail', '-3 hours', availableAt: '+5 minutes');
        $this->queued('failed', '-2 days');
        $this->queued('high', '-45 minutes');
        $this->queued('low', '-3 hours');

        $outcome = $this->outcome($this->backlog());

        self::assertSame([HealthCheckStatus::Unhealthy, 'oldest message waits 180 min (low)'], $outcome);
    }

    public function testAnIdleWorkerWithAnEmptyQueueIsNotStalled(): void
    {
        $check = $this->stalled();

        $outcome = $this->outcome($check);

        self::assertSame([HealthCheckStatus::Healthy, 'ok'], $outcome);
    }

    public function testAMessageYoungerThanTheLimitIsNotStalledYet(): void
    {
        $this->queued('low', '-10 minutes');

        $outcome = $this->outcome($this->stalled());

        self::assertSame([HealthCheckStatus::Healthy, 'ok'], $outcome);
    }

    public function testOldReadyMessagesWithoutAnyHandlingAreStalled(): void
    {
        $this->queued('low', '-10 minutes');
        $this->queued('low', '-40 minutes');
        $this->queued('high', '-20 minutes');

        $outcome = $this->outcome($this->stalled());

        self::assertSame([HealthCheckStatus::Unhealthy, '3 message(s) waiting, no handling recorded'], $outcome);
    }

    public function testOldReadyMessagesWithoutARecentAttemptAreStalled(): void
    {
        $this->queued('low', '-10 minutes');
        $this->queued('low', '-40 minutes');
        $this->queued('high', '-20 minutes');
        $this->activity('-30 minutes');

        $outcome = $this->outcome($this->stalled());

        self::assertSame([HealthCheckStatus::Unhealthy, '3 message(s) waiting, no handling for 30 min'], $outcome);
    }

    public function testAWorkerThatIsBusyIsNotStalled(): void
    {
        $this->queued('low', '-10 minutes');
        $this->queued('low', '-40 minutes');
        $this->queued('high', '-20 minutes');
        $this->activity('-30 minutes');
        $this->activity('-2 minutes');

        $outcome = $this->outcome($this->stalled());

        self::assertSame([HealthCheckStatus::Healthy, 'ok'], $outcome);
    }

    public function testQueuesThatCannotBeReadAreDegradedInsteadOfHealthy(): void
    {
        $query = new MessengerHealthQuery($this->connection(), new MessengerQueueAccess('redis://localhost'));

        $backlog = $this->outcome(new MessengerBacklogHealthCheck($query, $this->settings(), $this->clock()));
        $stalled = $this->outcome(new MessengerStalledHealthCheck($query, $this->settings(), $this->clock()));

        self::assertSame([HealthCheckStatus::Degraded, 'unknown: the queues cannot be read'], $backlog);
        self::assertSame([HealthCheckStatus::Degraded, 'unknown: the queues cannot be read'], $stalled);
    }

    public function testTenAttemptsAreTooFewToJudgeTheRetryRate(): void
    {
        $this->metric('-2 hours', attempts: 10, retried: 5);

        $outcome = $this->outcome($this->retries());

        self::assertSame([HealthCheckStatus::Healthy, 'ok'], $outcome);
    }

    public function testOnlyTheLast24HoursCountForTheRetryRate(): void
    {
        $this->metric('-2 hours', attempts: 10, retried: 5);
        $this->metric('-30 hours', attempts: 100, retried: 50);

        $outcome = $this->outcome($this->retries());

        self::assertSame([HealthCheckStatus::Healthy, 'ok'], $outcome);
    }

    public function testARetryRateOverTheLimitIsDegraded(): void
    {
        $this->metric('-2 hours', attempts: 10, retried: 5);
        $this->metric('-30 hours', attempts: 100, retried: 50);
        $this->metric('-5 hours', attempts: 30, retried: 1);

        $outcome = $this->outcome($this->retries());

        self::assertSame([HealthCheckStatus::Degraded, 'retry rate 15.0 % (6 of 40 attempts in 24 h)'], $outcome);
    }

    public function testWithoutARunLogNoJobIsOverdue(): void
    {
        $check = $this->jobs($this->scheduledJobsConfig());

        $outcome = $this->outcome($check);

        self::assertSame([HealthCheckStatus::Healthy, 'ok'], $outcome);
    }

    public function testAJobThatNeverRanCountsFromTheStartOfTheRunLog(): void
    {
        $this->finishedRun('hourly_job', 'succeeded', '-30 minutes');
        $this->finishedRun('no_interval', 'failed', '-30 days');

        $outcome = $this->outcome($this->jobs($this->scheduledJobsConfig()));

        self::assertSame([HealthCheckStatus::Unhealthy, 'overdue: daily_job (720 h)'], $outcome);
    }

    public function testASkippedRunProvesTheJobRan(): void
    {
        $this->finishedRun('hourly_job', 'succeeded', '-30 minutes');
        $this->finishedRun('no_interval', 'failed', '-30 days');
        $this->finishedRun('daily_job', 'skipped', '-26 hours');

        $outcome = $this->outcome($this->jobs($this->scheduledJobsConfig()));

        self::assertSame([HealthCheckStatus::Degraded, 'overdue: daily_job (26 h)'], $outcome);
    }

    public function testAFailedLastRunIsDegraded(): void
    {
        $this->finishedRun('hourly_job', 'succeeded', '-30 minutes');
        $this->finishedRun('no_interval', 'failed', '-30 days');
        $this->finishedRun('daily_job', 'skipped', '-26 hours');
        $this->finishedRun('daily_job', 'failed', '-1 hour');

        $outcome = $this->outcome($this->jobs($this->scheduledJobsConfig()));

        self::assertSame([HealthCheckStatus::Degraded, 'last run failed: daily_job'], $outcome);
    }

    /**
     * label => [last migration, status, value].
     *
     * @return array<string, array{string, HealthCheckStatus, string}>
     */
    public static function deploys(): array
    {
        return [
            'deployed 2 h ago: within the daily interval' => ['-2 hours', HealthCheckStatus::Healthy, 'ok'],
            'one interval after the deploy' => ['-26 hours', HealthCheckStatus::Degraded, 'overdue: new_job (26 h)'],
            'more than twice the interval after the deploy' => ['-51 hours', HealthCheckStatus::Unhealthy, 'overdue: new_job (51 h)'],
            'a migration before the run log started does not count' => ['-40 days', HealthCheckStatus::Unhealthy, 'overdue: new_job (720 h)'],
        ];
    }

    #[DataProvider('deploys')]
    public function testAJobAddedByARecentDeployCountsFromTheLastMigration(string $migratedAt, HealthCheckStatus $status, string $value): void
    {
        $config = new JobRunThresholdConfig([
            'old_job' => ['slow_seconds' => null, 'long_seconds' => null, 'memory_mb' => null, 'overdue_after_minutes' => 120],
            'new_job' => ['slow_seconds' => null, 'long_seconds' => null, 'memory_mb' => null, 'overdue_after_minutes' => 1500],
        ]);
        // The run log starts 30 days ago; old_job ran recently, new_job never ran.
        $this->finishedRun('old_job', 'succeeded', '-30 days');
        $this->finishedRun('old_job', 'succeeded', '-30 minutes');
        $this->migratedAt($migratedAt);

        $outcome = $this->outcome($this->jobs($config));

        self::assertSame([$status, $value], $outcome);
    }

    public function testTheLastMigrationIsReadFromTheMigrationsTable(): void
    {
        $this->migratedAt('-3 hours');

        self::assertEquals($this->at('-3 hours'), $this->query()->lastMigrationAt());
    }

    public function testWithoutTheMigrationsTableNoMigrationIsKnown(): void
    {
        $this->hideTheMigrationsTable();

        $lastMigration = $this->query()->lastMigrationAt();

        self::assertNull($lastMigration);
    }

    public function testWithoutTheMigrationsTableTheJobsCountFromTheRunLog(): void
    {
        $this->hideTheMigrationsTable();
        $this->finishedRun('old_job', 'succeeded', '-30 hours');
        $config = new JobRunThresholdConfig([
            'new_job' => ['slow_seconds' => null, 'long_seconds' => null, 'memory_mb' => null, 'overdue_after_minutes' => 1500],
        ]);

        $outcome = $this->outcome($this->jobs($config));

        self::assertSame([HealthCheckStatus::Degraded, 'overdue: new_job (30 h)'], $outcome);
    }

    public function testEnoughAttemptsWithFewRetriesAreHealthy(): void
    {
        $this->metric('-1 hour', attempts: 30, retried: 3);

        self::assertSame([HealthCheckStatus::Healthy, 'ok'], $this->outcome($this->retries()), '10 % is still within the limit');
    }

    public function testWithoutAnyJobIntervalTheJobsAreNotChecked(): void
    {
        $this->finishedRun('some_job', 'failed', '-10 days');
        $config = new JobRunThresholdConfig([
            'some_job' => ['slow_seconds' => 10, 'long_seconds' => 20, 'memory_mb' => null],
        ]);

        $outcome = $this->outcome($this->jobs($config));

        self::assertSame([HealthCheckStatus::Healthy, 'ok'], $outcome);
    }

    public function testNoJobsHaveNoLastFinishedRuns(): void
    {
        $this->finishedRun('some_job', 'failed', '-10 days');

        $runs = $this->query()->lastFinishedRuns([]);

        self::assertSame([], $runs);
    }

    public function testLongJobListsAreShortened(): void
    {
        $config = $this->hourlyJobs(['a_job', 'b_job', 'c_job', 'd_job', 'e_job']);
        $this->finishedRun('other', 'succeeded', '-90 minutes');

        $outcome = $this->outcome($this->jobs($config));

        self::assertSame([HealthCheckStatus::Degraded, 'overdue: a_job (91 min), b_job (91 min), c_job (91 min) +2'], $outcome);
    }

    public function testTheChecksAreWiredAndKeepTheirStatusInTheReport(): void
    {
        $this->queued('low', '-3 hours');

        $report = self::getContainer()->get(HealthCheckService::class)->check();

        self::assertSame(HealthCheckStatus::Unhealthy, $report->status);
        self::assertSame(HealthCheckStatus::Unhealthy, $report->statusOf('messenger_backlog'));
        self::assertSame(HealthCheckStatus::Unhealthy, $report->statusOf('messenger_stalled'));
        self::assertSame(HealthCheckStatus::Healthy, $report->statusOf('messenger_retries'));
        self::assertArrayHasKey('scheduled_jobs', $report->checks);
        self::assertSame(['database' => 'ok', 'storage' => $report->checks['storage']], $report->toPublicArray()['checks'], 'the Messenger checks stay private');
    }

    /**
     * @return array{HealthCheckStatus, string}
     */
    private function outcome(HealthCheckContributorInterface $check): array
    {
        $result = $check->check();

        return [$result->status, $result->value];
    }

    /** An hourly and a daily job with an expected interval, and one job without. */
    private function scheduledJobsConfig(): JobRunThresholdConfig
    {
        return new JobRunThresholdConfig([
            'hourly_job' => ['slow_seconds' => null, 'long_seconds' => null, 'memory_mb' => null, 'overdue_after_minutes' => 120],
            'daily_job' => ['slow_seconds' => null, 'long_seconds' => null, 'memory_mb' => null, 'overdue_after_minutes' => 1500],
            'no_interval' => ['slow_seconds' => 10, 'long_seconds' => 20, 'memory_mb' => null],
        ]);
    }

    /**
     * @param list<string> $jobs
     */
    private function hourlyJobs(array $jobs): JobRunThresholdConfig
    {
        $intervals = [];
        foreach ($jobs as $job) {
            $intervals[$job] = ['slow_seconds' => null, 'long_seconds' => null, 'memory_mb' => null, 'overdue_after_minutes' => 60];
        }

        return new JobRunThresholdConfig($intervals);
    }

    /** DDL is transactional in PostgreSQL, so the rollback after the test restores the table. */
    private function hideTheMigrationsTable(): void
    {
        $this->connection()->executeStatement('ALTER TABLE doctrine_migration_versions RENAME TO doctrine_migration_versions_hidden');
    }

    private function backlog(): MessengerBacklogHealthCheck
    {
        return new MessengerBacklogHealthCheck($this->query(), $this->settings(), $this->clock());
    }

    private function stalled(): MessengerStalledHealthCheck
    {
        return new MessengerStalledHealthCheck($this->query(), $this->settings(), $this->clock());
    }

    private function retries(): MessengerRetryHealthCheck
    {
        return new MessengerRetryHealthCheck($this->query(), $this->settings(), $this->clock());
    }

    private function jobs(JobRunThresholdConfig $config): ScheduledJobsHealthCheck
    {
        return new ScheduledJobsHealthCheck($this->query(), $config, $this->clock());
    }

    private function settings(): MessengerHealthSettings
    {
        return new MessengerHealthSettings([
            'backlog_warning_minutes' => 30,
            'backlog_critical_minutes' => 120,
            'stalled_after_minutes' => 15,
            'retry_rate_warning_percent' => 10,
            'retry_min_attempts' => 20,
        ]);
    }

    private function clock(): MockClock
    {
        return new MockClock(self::NOW, 'UTC');
    }

    private function at(string $relative): \DateTimeImmutable
    {
        return new \DateTimeImmutable(self::NOW, new \DateTimeZone('UTC'))->modify($relative);
    }

    private function queued(string $queue, string $createdAt, ?string $availableAt = null): void
    {
        $this->connection()->insert('messenger_messages', [
            'body' => 'x',
            'headers' => '{}',
            'queue_name' => $queue,
            'created_at' => $this->at($createdAt)->format('Y-m-d H:i:s'),
            'available_at' => $this->at($availableAt ?? $createdAt)->format('Y-m-d H:i:s'),
        ]);
    }

    private function activity(string $at): void
    {
        $this->metric($at, attempts: 1, retried: 0);
    }

    private function metric(string $at, int $attempts, int $retried): void
    {
        $time = $this->at($at);
        $this->connection()->executeStatement(
            <<<'SQL'
INSERT INTO messenger_metric (granularity, bucket_start, message_class, transport, attempts, handled, retried, last_activity_at)
VALUES ('hour', :bucket, 'App\Example', 'async_priority_low', :attempts, :handled, :retried, :at)
ON CONFLICT (granularity, bucket_start, message_class, transport) DO UPDATE SET
    attempts = messenger_metric.attempts + EXCLUDED.attempts, retried = messenger_metric.retried + EXCLUDED.retried,
    last_activity_at = GREATEST(messenger_metric.last_activity_at, EXCLUDED.last_activity_at)
SQL,
            ['bucket' => $time->format('Y-m-d H:00:00+00:00'), 'attempts' => $attempts, 'handled' => $attempts - $retried, 'retried' => $retried, 'at' => $time->format('Y-m-d H:i:sP')],
        );
    }

    private function finishedRun(string $job, string $status, string $finishedAt): void
    {
        $finished = $this->at($finishedAt);
        $this->connection()->insert('job_run', [
            'id' => $job.'-'.$finished->getTimestamp(),
            'job' => $job,
            'triggered_by' => 'scheduler',
            'status' => $status,
            'started_at' => $finished->modify('-1 minute')->format('Y-m-d H:i:sP'),
            'finished_at' => $finished->format('Y-m-d H:i:sP'),
        ]);
    }

    /** Doctrine Migrations stores executed_at without a zone in PHP's default time zone (UTC here). */
    private function migratedAt(string $relative): void
    {
        $this->connection()->executeStatement(
            'UPDATE doctrine_migration_versions SET executed_at = :at',
            ['at' => $this->at($relative)->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i:s')],
        );
    }

    private function query(): MessengerHealthQuery
    {
        return new MessengerHealthQuery($this->connection(), new MessengerQueueAccess('doctrine://default'));
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
