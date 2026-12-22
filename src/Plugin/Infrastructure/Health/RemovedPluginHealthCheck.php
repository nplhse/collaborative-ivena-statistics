<?php

declare(strict_types=1);

namespace App\Plugin\Infrastructure\Health;

use App\Shared\Application\Health\HealthCheckContributorInterface;
use App\Shared\Application\Health\HealthCheckResult;
use App\Shared\Application\Health\HealthCheckStatus;
use Doctrine\Migrations\DependencyFactory;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * A plugin removed with its data kept (ADR 057, "Removal of a plugin", #2873) makes Application Health `degraded`:
 * the shortcut is a temporary state. A removed plugin is recognised by executed migrations of a namespace that no
 * migrations path names any more, as on the page "Plugins". Not public as a check.
 */
final readonly class RemovedPluginHealthCheck implements HealthCheckContributorInterface
{
    public const string KEY = 'plugins';

    public function __construct(
        #[Autowire(service: 'doctrine.migrations.dependency_factory')]
        private DependencyFactory $migrations,
    ) {
    }

    #[\Override]
    public function check(): HealthCheckResult
    {
        $configured = $this->migrations->getConfiguration()->getMigrationDirectories();

        $removed = [];
        foreach ($this->migrations->getMetadataStorage()->getExecutedMigrations()->getItems() as $migration) {
            $version = (string) $migration->getVersion();
            $separator = strrpos($version, '\\');
            $namespace = false === $separator ? '' : substr($version, 0, $separator);
            if (!isset($configured[$namespace])) {
                $removed[$namespace] = true;
            }
        }

        if ([] === $removed) {
            return new HealthCheckResult(self::KEY, HealthCheckStatus::Healthy, 'ok');
        }

        ksort($removed);

        return new HealthCheckResult(self::KEY, HealthCheckStatus::Degraded, 'removed, data not purged: '.implode(', ', array_keys($removed)));
    }
}
