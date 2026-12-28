<?php

declare(strict_types=1);

namespace App\Encounter\Application\Plugin;

use App\Encounter\Application\Dimension\EncounterDimensionRegistry;
use App\Encounter\Contract\Plugin\EncounterPluginBundleInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The plugin a contribution belongs to (ADR 059, #2900): the registered encounter plugin bundle whose folder holds the
 * contribution's class, as for the page "Plugins" (EncounterSchemaComponents). Grant checks for data of one plugin use
 * its key. Imports, pending assignments and assignment decisions store their schema; the schema leads to the plugin.
 *
 * A contribution outside every plugin bundle (the test schema `probe`) and a schema that is not registered (its plugin
 * was removed) have no plugin: only a grant for all plugins covers their data.
 */
final readonly class EncounterPluginResolver
{
    /**
     * @param array<string, class-string>                           $bundles         by bundle name
     * @param array<string, array{path: string, namespace: string}> $bundlesMetadata by bundle name
     */
    public function __construct(
        private EncounterDimensionRegistry $schemas,
        #[Autowire(param: 'kernel.bundles')]
        private array $bundles,
        #[Autowire(param: 'kernel.bundles_metadata')]
        private array $bundlesMetadata,
    ) {
    }

    public function ofSchema(string $schema): ?string
    {
        return $this->schemas->has($schema) ? $this->ofObject($this->schemas->get($schema)) : null;
    }

    public function ofObject(object $contribution): ?string
    {
        $file = realpath((string) new \ReflectionObject($contribution)->getFileName());
        if (false === $file) {
            return null;
        }

        foreach ($this->bundles as $name => $class) {
            if (!is_a($class, EncounterPluginBundleInterface::class, true)) {
                continue;
            }

            $folder = realpath($this->bundlesMetadata[$name]['path']);
            if (false !== $folder && str_starts_with($file, $folder.\DIRECTORY_SEPARATOR)) {
                return $class::pluginKey();
            }
        }

        return null;
    }
}
