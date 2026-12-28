<?php

declare(strict_types=1);

namespace App\Plugin\Infrastructure;

use App\Kernel;
use App\Plugin\Application\InstalledPlugin;
use App\Plugin\Application\MigrationCounts;
use App\Plugin\Application\PluginComponentProviderInterface;
use App\Plugin\Application\PluginDatabaseCheckInterface;
use App\Plugin\Application\PluginKey;
use App\Plugin\Application\PluginStatus;
use App\Plugin\Contract\PluginBundleInterface;
use App\Plugin\Infrastructure\Repository\RegisteredPluginRepository;
use Composer\InstalledVersions;
use Composer\Semver\Semver;
use Doctrine\Migrations\DependencyFactory;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * Reads the state of the installed plugins (ADR 057): the plugin packages from Composer's installed metadata, their
 * migrations from Doctrine Migrations and their components from the component providers. A migration belongs to a
 * plugin when its migrations directory lies in the plugin's installation folder. The plugin keys come from the
 * registered plugin bundles (ADR 059); a bundle belongs to the package whose installation folder holds it. A package
 * with a registered plugin bundle is a plugin even if it does not require the plugin API (#3278).
 */
final readonly class PluginStatusReader
{
    /**
     * @param iterable<PluginComponentProviderInterface>            $providers
     * @param array<string, class-string>                           $bundles         by bundle name
     * @param array<string, array{path: string, namespace: string}> $bundlesMetadata by bundle name
     * @param iterable<PluginDatabaseCheckInterface>                $databaseChecks
     */
    public function __construct(
        #[Autowire(service: 'doctrine.migrations.dependency_factory')]
        private DependencyFactory $migrations,
        #[AutowireIterator(PluginComponentProviderInterface::TAG)]
        private iterable $providers,
        #[Autowire('%kernel.project_dir%/vendor/composer/installed.json')]
        private string $installedJson,
        #[Autowire(param: 'kernel.bundles')]
        private array $bundles,
        #[Autowire(param: 'kernel.bundles_metadata')]
        private array $bundlesMetadata,
        private RegisteredPluginRepository $registeredKeys,
        #[AutowireIterator(PluginDatabaseCheckInterface::TAG)]
        private iterable $databaseChecks,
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

        $bundles = [];
        foreach ($this->bundles as $name => $class) {
            if (is_a($class, PluginBundleInterface::class, true)) {
                $bundles[] = ['key' => $class::pluginKey(), 'path' => $this->bundlesMetadata[$name]['path']];
            }
        }

        $databaseProblems = [];
        foreach ($this->databaseChecks as $check) {
            array_push($databaseProblems, ...$check->problems());
        }

        return self::assemble(
            PluginApiCheck::packages($this->installedJson),
            \dirname($this->installedJson),
            $this->migrations->getConfiguration()->getMigrationDirectories(),
            $available,
            $executed,
            $this->providers,
            Kernel::PLUGIN_API_VERSION,
            $bundles,
            InstalledVersions::getRootPackage()['name'],
            $this->registeredKeys->packagesByKey(),
            $databaseProblems,
        );
    }

    /**
     * @param list<array{name: string, version?: string, install-path?: string, require?: array<string, string>}> $packages
     * @param array<string, string>                                                                               $migrationDirectories by namespace
     * @param list<string>                                                                                        $available            versions of the migrations in the code
     * @param list<string>                                                                                        $executed             versions in the migration table
     * @param iterable<PluginComponentProviderInterface>                                                          $providers
     * @param list<array{key: string, path: string}>                                                              $bundles              registered plugin bundles
     * @param string                                                                                              $rootPackage          the application package, for bundles outside every installed package
     * @param array<string, string>                                                                               $recordedPackages     package by recorded plugin key
     * @param list<string>                                                                                        $databaseProblems     problems of database objects that plugins supply
     */
    public static function assemble(array $packages, string $composerDir, array $migrationDirectories, array $available, array $executed, iterable $providers, string $apiVersion, array $bundles, string $rootPackage, array $recordedPackages, array $databaseProblems = []): PluginStatus
    {
        $providers = iterator_to_array($providers, false);

        $keys = [];
        foreach ($bundles as $bundle) {
            $bundlePath = self::realPath($bundle['path']);
            $package = $rootPackage;
            foreach ($packages as $candidate) {
                if (isset($candidate['install-path']) && self::isInside($bundlePath, self::realPath($composerDir.'/'.$candidate['install-path']))) {
                    $package = $candidate['name'];
                    break;
                }
            }
            $keys[] = new PluginKey($bundle['key'], $package, $recordedPackages[$bundle['key']] ?? null);
        }

        $plugins = [];
        foreach ($packages as $package) {
            $range = $package['require'][PluginApiCheck::PACKAGE] ?? null;
            $key = array_find($keys, static fn (PluginKey $key): bool => $key->package === $package['name']);
            if (null === $range && !$key instanceof PluginKey) {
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
                compatible: null !== $range && Semver::satisfies($apiVersion, $range),
                migrations: MigrationCounts::of(self::inNamespaces($available, $namespaces), self::inNamespaces($executed, $namespaces)),
                components: $components,
                key: $key,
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

        return new PluginStatus($apiVersion, $plugins, $withoutPlugin, $keys, $databaseProblems);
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
