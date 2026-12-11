<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Monitoring\Sentry;

use App\Shared\Application\Monitoring\Message\SchedulerHeartbeatMessage;
use Psr\Log\LoggerInterface;
use Sentry\CheckInStatus;
use Sentry\MonitorConfig;
use Sentry\MonitorSchedule;
use Sentry\State\HubInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Sends the check-in of the single Sentry cron monitor (#974, docs/05-operations/observability-sentry.md#scheduler-heartbeat).
 * The monitor is created or updated from the config sent with the check-in, so nothing has to be set up in Sentry.
 * Sentry opens an issue when two check-ins in a row are missed, i.e. after about 40 minutes without the scheduler
 * or its worker.
 *
 * Without Sentry nothing is sent; a failing check-in is logged and never fails the scheduler.
 *
 * @psalm-suppress UnusedClass Registered via #[AsMessageHandler].
 */
#[AsMessageHandler]
final readonly class SchedulerHeartbeatMessageHandler
{
    public const string MONITOR_SLUG = 'scheduler-heartbeat';
    public const string SCHEDULE = '*/15 * * * *';

    /** Minutes Sentry waits for a check-in after its expected time. */
    private const int CHECKIN_MARGIN_MINUTES = 10;
    private const int MAX_RUNTIME_MINUTES = 5;
    private const int FAILURE_ISSUE_THRESHOLD = 2;

    /** @psalm-suppress PossiblyUnusedMethod Autowired. */
    public function __construct(
        private HubInterface $hub,
        private SentryMonitoringSettings $monitoring,
        private LoggerInterface $logger,
    ) {
    }

    /** @psalm-suppress UnusedParam The message type selects the handler; it carries no data. */
    public function __invoke(SchedulerHeartbeatMessage $message): void
    {
        if (!$this->monitoring->isEnabled()) {
            return;
        }

        try {
            $this->hub->captureCheckIn(
                self::MONITOR_SLUG,
                CheckInStatus::ok(),
                null,
                new MonitorConfig(
                    MonitorSchedule::crontab(self::SCHEDULE),
                    self::CHECKIN_MARGIN_MINUTES,
                    self::MAX_RUNTIME_MINUTES,
                    'UTC',
                    self::FAILURE_ISSUE_THRESHOLD,
                    1,
                ),
            );
        } catch (\Throwable $e) {
            $this->logger->warning('sentry.heartbeat.failed', ['exception' => $e::class]);
        }
    }
}
