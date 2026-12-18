<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Monitoring\Health;

use App\Shared\Application\Health\HealthCheckContributorInterface;
use App\Shared\Application\Health\HealthCheckResult;
use App\Shared\Application\Health\HealthCheckStatus;
use App\Shared\Infrastructure\Maintenance\MaintenanceMode;

/**
 * Maintenance mode in Application Health (#1680, ADR 046): `degraded` while it is on, so a mode that was not switched
 * off after a deploy shows up in the admin dashboard. `/health` stays reachable during the maintenance and answers 503
 * with the status `maintenance` (#2588, ADR 056). Not public as a check; the health watch does not report it.
 *
 * @psalm-suppress UnusedClass Tagged via HealthCheckContributorInterface.
 */
final readonly class MaintenanceHealthCheck implements HealthCheckContributorInterface
{
    public const string KEY = 'maintenance';

    public function __construct(
        private MaintenanceMode $maintenanceMode,
    ) {
    }

    #[\Override]
    public function check(): HealthCheckResult
    {
        if (!$this->maintenanceMode->isEnabled()) {
            return new HealthCheckResult(self::KEY, HealthCheckStatus::Healthy, 'off');
        }

        return new HealthCheckResult(self::KEY, HealthCheckStatus::Degraded, $this->maintenanceMode->isReadOnly() ? 'read-only' : 'on');
    }
}
