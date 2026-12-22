<?php

declare(strict_types=1);

namespace App\Plugin\Infrastructure\Health;

use App\Shared\Application\Health\HealthCheckContributorInterface;
use App\Shared\Application\Health\HealthCheckResult;
use App\Shared\Application\Health\HealthCheckStatus;
use App\Shared\Application\Plugin\RemovedPluginsInterface;

/**
 * A plugin removed with its data kept (ADR 057, "Removal of a plugin", #2873) makes Application Health `degraded`:
 * the shortcut is a temporary state. Not public as a check.
 */
final readonly class RemovedPluginHealthCheck implements HealthCheckContributorInterface
{
    public const string KEY = 'plugins';

    public function __construct(
        private RemovedPluginsInterface $removedPlugins,
    ) {
    }

    #[\Override]
    public function check(): HealthCheckResult
    {
        $removed = $this->removedPlugins->namespaces();
        if ([] === $removed) {
            return new HealthCheckResult(self::KEY, HealthCheckStatus::Healthy, 'ok');
        }

        return new HealthCheckResult(self::KEY, HealthCheckStatus::Degraded, 'removed, data not purged: '.implode(', ', $removed));
    }
}
