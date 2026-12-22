<?php

declare(strict_types=1);

namespace App\Plugin\Infrastructure;

use App\Shared\Application\Plugin\RemovedPluginsInterface;
use Doctrine\Migrations\DependencyFactory;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * A plugin removed with its data kept leaves executed migrations of a namespace that no migrations path names any
 * more, as on the page "Plugins" (ADR 057, "executed unavailable").
 */
#[AsAlias(RemovedPluginsInterface::class)]
final readonly class RemovedPlugins implements RemovedPluginsInterface
{
    public function __construct(
        #[Autowire(service: 'doctrine.migrations.dependency_factory')]
        private DependencyFactory $migrations,
    ) {
    }

    #[\Override]
    public function namespaces(): array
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
        ksort($removed);

        return array_keys($removed);
    }
}
