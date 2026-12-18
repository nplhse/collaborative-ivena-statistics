<?php

declare(strict_types=1);

namespace App\Plugin\Infrastructure;

use App\Kernel;
use App\Plugin\Application\InstalledPlugin;
use App\Plugin\Application\MigrationCounts;
use App\Plugin\Application\PluginComponentProviderInterface;
use App\Plugin\Application\PluginStatus;
use Composer\Semver\Semver;
use Doctrine\Migrations\DependencyFactory;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * Reads the state of the installed plugins (ADR 057): the plugin packages from Composer's installed metadata, their
 * migrations from Doctrine Migrations and their components from the component providers. A migration belongs to a
 * plugin when its migrations directory lies in the plugin's installation folder.
 */
final readonly class PluginStatusReader
{
    /**
     * @param iterable<PluginComponentProviderInterface> $providers
     *
     * @psalm-suppress PossiblyUnusedMethod Autowired.
     */
    public function __construct(
        #[Autowire(service: 'doctrine.migrations.dependency_factory')]
        private DependencyFactory $migrations,
        #[AutowireIterator(PluginComponentProviderInterface::TAG)]
        private iterable $providers,
        #[Autowire('%kernel.project_dir%/vendor/composer/installed.json')]
        private string $installedJson,
    ) {
    }

    public function read(): PluginStatus
    {
        $available = [];
        foreach ($this->migrations->getMigrationRepository()->getMigrations()->getItems() as $migration) {
            $available[] = (string) $migration->getVersion();
        }

        $executed = [];
        foreach ($this->migrations->getMetadataStorage()->getExecutedMigrations()->getItems() as $migration) {
            $executed[] = (string) $migration->getVersion();
        }

        return self::assemble(
            PluginApiCheck::packages($this->installedJson),
            \dirname($this->installedJson),
            $this->migrations->getConfiguration()->getMigrationDirectories(),
            $available,
            $executed,
            $this->providers,
            Kernel::PLUGIN_API_VERSION,
        );
    }

    /**
     * @param list<array{name: string, version?: string, install-path?: string, require?: array<string, string>}> $packages
     * @param array<string, string>                                                                               $migrationDirectories by namespace
     * @param list<string>                                                                                        $available            versions of the migrations in the code
     * @param list<string>                                                                                        $executed             versions in the migration table
     * @param iterable<PluginComponentProviderInterface>                                                          $providers
     */
    public static function assemble(array $packages, string $composerDir, array $migrationDirectories, array $available, array $executed, iterable $providers, string $apiVersion): PluginStatus
    {
        $providers = iterator_to_array($providers, false);

        $plugins = [];
        foreach ($packages as $package) {
            $range = $package['require'][PluginApiCheck::PACKAGE] ?? null;
            if (null === $range) {
                continue;
            }

            $installPath = self::realPath($composerDir.'/'.($package['install-path'] ?? ''));
            $namespaces = array_keys(array_filter(
                $migrationDirectories,
                static fn (string $directory): bool => self::isInside(self::realPath($directory), $installPath),
            ));

            $components = [];
            foreach ($providers as $provider) {
                $components[$provider::class] = ['label' => $provider->label(), 'identifiers' => $provider->componentsIn($installPath)];
            }

            $plugins[] = new InstalledPlugin(
                name: $package['name'],
                version: $package['version'] ?? '',
                apiRange: $range,
                compatible: Semver::satisfies($apiVersion, $range),
                migrations: MigrationCounts::of(self::inNamespaces($available, $namespaces), self::inNamespaces($executed, $namespaces)),
                components: $components,
            );
        }

        $withoutPlugin = [];
        foreach ($providers as $provider) {
            $withoutPlugin[] = ['label' => $provider->label(), 'entries' => $provider->withoutPlugin()];
        }

        // Executed migrations of a namespace that no migrations path names any more: a removed plugin (ADR 057,
        // "executed unavailable"). The core namespace is always configured, so it never appears here.
        $orphans = [];
        foreach ($executed as $version) {
            $namespace = self::namespaceOf($version);
            if (!isset($migrationDirectories[$namespace])) {
                $orphans[$namespace] = ($orphans[$namespace] ?? 0) + 1;
            }
        }
        ksort($orphans);
        $withoutPlugin[] = [
            'label' => new TranslatableMessage('plugins.without_plugin.migrations', domain: 'plugin'),
            'entries' => array_map(
                static fn (int $count): TranslatableMessage => new TranslatableMessage('plugins.without_plugin.migration_count', ['count' => $count], 'plugin'),
                $orphans,
            ),
        ];

        return new PluginStatus($apiVersion, $plugins, $withoutPlugin);
    }

    /**
     * @param list<string> $versions
     * @param list<string> $namespaces
     *
     * @return list<string>
     */
    private static function inNamespaces(array $versions, array $namespaces): array
    {
        return array_values(array_filter($versions, static fn (string $version): bool => \in_array(self::namespaceOf($version), $namespaces, true)));
    }

    private static function namespaceOf(string $version): string
    {
        $separator = strrpos($version, '\\');

        return false === $separator ? '' : substr($version, 0, $separator);
    }

    private static function realPath(string $path): string
    {
        $real = realpath($path);

        return false === $real ? rtrim($path, '/') : $real;
    }

    private static function isInside(string $path, string $folder): bool
    {
        return $path === $folder || str_starts_with($path, $folder.\DIRECTORY_SEPARATOR);
    }
}
