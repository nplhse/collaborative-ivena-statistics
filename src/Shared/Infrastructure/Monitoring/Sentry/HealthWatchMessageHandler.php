<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Monitoring\Sentry;

use App\Shared\Application\Health\HealthCheckService;
use App\Shared\Application\Health\HealthCheckStatus;
use App\Shared\Application\Monitoring\Message\WatchHealthMessage;
use App\Shared\Infrastructure\Maintenance\MaintenanceMode;
use App\Shared\Infrastructure\Monitoring\Health\MaintenanceHealthCheck;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Sentry\Event;
use Sentry\Severity;
use Sentry\State\HubInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Brings `degraded` and `unhealthy` checks to Sentry without someone opening the admin dashboard (#2588, ADR 056).
 * Only changes are reported: a check that gets worse sends one warning event, grouped into one issue per check; a
 * check that is healthy again logs `health.recovered`. The last status of each check is kept in the app cache, so
 * after a deploy a failing check is reported once more, into the same issue.
 *
 * Nothing runs during a maintenance, which the uptime monitor and the maintenance logs cover, and nothing runs
 * without Sentry. A failing report is logged and never fails the scheduler.
 *
 * @psalm-suppress UnusedClass Registered via #[AsMessageHandler].
 */
#[AsMessageHandler]
final readonly class HealthWatchMessageHandler
{
    private const string CACHE_KEY_PREFIX = 'health_watch.';

    /** @psalm-suppress PossiblyUnusedMethod Autowired. */
    public function __construct(
        private HealthCheckService $healthCheckService,
        private MaintenanceMode $maintenanceMode,
        private CacheItemPoolInterface $cacheApp,
        private HubInterface $hub,
        private SentryMonitoringSettings $monitoring,
        private LoggerInterface $logger,
    ) {
    }

    /** @psalm-suppress UnusedParam The message type selects the handler; it carries no data. */
    public function __invoke(WatchHealthMessage $message): void
    {
        if (!$this->monitoring->isEnabled() || $this->maintenanceMode->isEnabled()) {
            return;
        }

        $report = $this->healthCheckService->check();
        foreach ($report->statuses as $key => $status) {
            if (MaintenanceHealthCheck::KEY === $key) {
                continue;
            }

            $item = $this->cacheApp->getItem(self::CACHE_KEY_PREFIX.$key);
            $previous = HealthCheckStatus::tryFrom((string) $item->get()) ?? HealthCheckStatus::Healthy;
            if ($previous === $status) {
                continue;
            }

            if ($previous->worst($status) === $status) {
                $this->report($key, $status, $report->checks[$key] ?? '');
            } elseif (HealthCheckStatus::Healthy === $status) {
                $this->logger->warning('health.recovered', ['check' => $key]);
            }

            $this->cacheApp->save($item->set($status->value));
        }
    }

    private function report(string $key, HealthCheckStatus $status, string $value): void
    {
        $event = Event::createEvent();
        $event->setLevel(Severity::warning());
        $event->setMessage(\sprintf('Health check %s is %s', $key, $status->value));
        $event->setFingerprint(['health-check', $key]);
        $event->setTags(['health.check' => $key, 'health.status' => $status->value]);
        $event->setExtra(['value' => $value]);

        try {
            $this->hub->captureEvent($event);
        } catch (\Throwable $e) {
            $this->logger->warning('sentry.health_watch.failed', ['exception' => $e::class]);
        }
    }
}
