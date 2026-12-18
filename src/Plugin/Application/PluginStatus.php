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
     * @param list<array{label: TranslatableInterface, entries: array<string, TranslatableInterface>}> $withoutPlugin data of plugins that are not installed, by kind
     */
    public function __construct(
        public string $apiVersion,
        public array $plugins,
        public array $withoutPlugin,
    ) {
    }

    public function withoutPluginCount(): int
    {
        return array_sum(array_map(static fn (array $kind): int => \count($kind['entries']), $this->withoutPlugin));
    }

    /**
     * What `app:plugin:status --strict` refuses: an incompatible plugin, migrations of a plugin that have not run,
     * and executed migrations of an installed plugin whose class is gone. Data without an installed plugin is an
     * expected state after a removal, so it is not a problem.
     *
     * @return list<string>
     */
    public function problems(): array
    {
        $problems = [];
        foreach ($this->plugins as $plugin) {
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

        return $problems;
    }
}
