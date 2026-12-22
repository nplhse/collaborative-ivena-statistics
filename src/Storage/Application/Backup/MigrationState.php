<?php

declare(strict_types=1);

namespace App\Storage\Application\Backup;

/**
 * How the migration state of a backup relates to this application (ADR 038, "Restore").
 *
 * A backup may be older (it lacks migrations the code knows: restore, then migrate) but not newer (it holds
 * migrations the code does not know: its schema cannot be described by this code, so the restore is refused).
 *
 * Executed migrations of a namespace this application does not configure belong to a plugin that is removed with its
 * data kept (ADR 057, #2873). They do not make the backup newer: the plugin's tables are restored as they are.
 */
final readonly class MigrationState
{
    /**
     * @param list<string> $pending       migrations the code knows but the backup has not executed
     * @param list<string> $unknown       migrations of a configured namespace the backup has executed but the code
     *                                    does not know
     * @param list<string> $removedPlugin migrations the backup has executed in a namespace this application does not
     *                                    configure
     */
    public function __construct(
        public array $pending,
        public array $unknown,
        public array $removedPlugin,
    ) {
    }

    /**
     * @param list<string> $executed   migrations executed in the backup
     * @param list<string> $available  migrations of this application
     * @param list<string> $namespaces migration namespaces of this application
     */
    public static function compare(array $executed, array $available, array $namespaces): self
    {
        $unknown = [];
        $removedPlugin = [];
        foreach (array_diff($executed, $available) as $version) {
            if (\in_array(self::namespaceOf($version), $namespaces, true)) {
                $unknown[] = $version;
            } else {
                $removedPlugin[] = $version;
            }
        }

        return new self(array_values(array_diff($available, $executed)), $unknown, $removedPlugin);
    }

    /**
     * @return list<string> the namespaces of the removed plugins' migrations
     */
    public function removedPluginNamespaces(): array
    {
        return array_values(array_unique(array_map(self::namespaceOf(...), $this->removedPlugin)));
    }

    public function isNewer(): bool
    {
        return [] !== $this->unknown;
    }

    public function isOlder(): bool
    {
        return [] !== $this->pending;
    }

    private static function namespaceOf(string $version): string
    {
        $separator = strrpos($version, '\\');

        return false === $separator ? '' : substr($version, 0, $separator);
    }
}
