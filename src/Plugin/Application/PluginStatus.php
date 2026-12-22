<?php

declare(strict_types=1);

namespace App\Plugin\Application;

use Symfony\Contracts\Translation\TranslatableInterface;

/**
 * Installation and integration state of the plugins (ADR 057, "Admin page Plugins"): the data of the page "Plugins"
 * and of `app:plugin:status`. It says whether plugins are installed, compatible and migrated, not whether they work.
 */
final readonly class PluginStatus
{
    /**
     * @param list<InstalledPlugin>                                                                    $plugins
     * @param list<array{label: TranslatableInterface, entries: array<string, TranslatableInterface>}> $withoutPlugin    data of plugins that are not installed, by kind
     * @param list<PluginKey>                                                                          $keys             the keys of all registered plugin bundles, also those outside
     *                                                                                                                   an installed package (the test bundle)
     * @param list<string>                                                                             $databaseProblems problems of database objects that plugins supply
     */
    public function __construct(
        public string $apiVersion,
        public array $plugins,
        public array $withoutPlugin,
        public array $keys,
        public array $databaseProblems = [],
    ) {
    }

    public function withoutPluginCount(): int
    {
        return array_sum(array_map(static fn (array $kind): int => \count($kind['entries']), $this->withoutPlugin));
    }

    /**
     * What `app:plugin:status --strict` refuses: an incompatible plugin, migrations of a plugin that have not run,
     * executed migrations of an installed plugin whose class is gone, a plugin package whose bundle is not registered
     * (an unfinished removal, ADR 057, #2906), a plugin key recorded for another package and a database object of a
     * plugin that does not meet its contract (ADR 059). Data without an installed plugin is an expected state after a
     * removal, so it is not a problem.
     *
     * @return list<string>
     */
    public function problems(): array
    {
        $problems = [];
        foreach ($this->plugins as $plugin) {
            if (!$plugin->isRegistered()) {
                $problems[] = \sprintf('%s is installed, but its bundle is not registered in config/bundles.php.', $plugin->name);
            }
            if (!$plugin->compatible) {
                $problems[] = \sprintf('%s requires the plugin API %s, but the application provides %s.', $plugin->name, $plugin->apiRange, $this->apiVersion);
            }
            if ($plugin->migrations->new > 0) {
                $problems[] = \sprintf('%s has %d new migration(s).', $plugin->name, $plugin->migrations->new);
            }
            if ($plugin->migrations->executedUnavailable > 0) {
                $problems[] = \sprintf('%s has %d executed migration(s) whose class is not available.', $plugin->name, $plugin->migrations->executedUnavailable);
            }
        }

        foreach ($this->keys as $key) {
            if ($key->isTakenByAnotherPackage()) {
                $problems[] = \sprintf('The plugin key "%s" of %s belongs to %s.', $key->key, $key->package, $key->recordedPackage);
            }
        }

        return [...$problems, ...$this->databaseProblems];
    }

    /**
     * Keys of registered plugin bundles that are not recorded yet.
     *
     * @return list<PluginKey>
     */
    public function unrecordedKeys(): array
    {
        return array_values(array_filter($this->keys, static fn (PluginKey $key): bool => null === $key->recordedPackage));
    }
}
