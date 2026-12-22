<?php

declare(strict_types=1);

namespace App\Plugin\Infrastructure\Obligation;

use App\Plugin\Contract\PluginBundleInterface;
use App\Shared\Application\Plugin\PluginObligationCheckInterface;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Routing\RouteCollection;

/**
 * No route name is defined twice (#2893). Symfony keeps the last route of a name and drops the other without a
 * message, so the check loads every routing file of the core and the routes of every plugin bundle on their own.
 */
final readonly class RouteNameCheck implements PluginObligationCheckInterface
{
    /**
     * @param array<string, class-string>                           $bundles         by bundle name
     * @param array<string, array{path: string, namespace: string}> $bundlesMetadata by bundle name
     */
    public function __construct(
        #[Autowire(service: 'routing.loader')]
        private LoaderInterface $loader,
        #[Autowire(param: 'kernel.project_dir')]
        private string $projectDir,
        #[Autowire(param: 'kernel.environment')]
        private string $environment,
        #[Autowire(param: 'kernel.bundles')]
        private array $bundles,
        #[Autowire(param: 'kernel.bundles_metadata')]
        private array $bundlesMetadata,
    ) {
    }

    #[\Override]
    public function problems(): array
    {
        return self::duplicates($this->sources());
    }

    /**
     * @param array<string, RouteCollection> $sources routes by the name of their source
     *
     * @return list<string>
     */
    public static function duplicates(array $sources): array
    {
        $definedIn = [];
        foreach ($sources as $source => $routes) {
            foreach (array_keys($routes->all()) as $name) {
                $definedIn[$name][] = $source;
            }
        }
        ksort($definedIn);

        $problems = [];
        foreach ($definedIn as $name => $names) {
            if (\count($names) > 1) {
                $problems[] = \sprintf('The route name "%s" is defined in %s.', $name, implode(' and ', $names));
            }
        }

        return $problems;
    }

    /**
     * The routing files the kernel imports (`Kernel::configureRoutes()`), apart from the one that imports the plugin
     * routes, and the routes of each plugin bundle.
     *
     * @return array<string, RouteCollection>
     */
    private function sources(): array
    {
        $config = $this->projectDir.'/config';
        $files = [
            ...self::glob($config.'/routes/'.$this->environment.'/*.{php,yaml}'),
            ...self::glob($config.'/routes/*.{php,yaml}'),
            ...self::glob($config.'/routes.yaml'),
        ];

        $sources = [];
        foreach ($files as $file) {
            if ('plugins.php' === basename($file)) {
                continue;
            }
            $sources['core file '.substr($file, \strlen($this->projectDir) + 1)] = $this->load($file);
        }

        foreach ($this->bundles as $name => $class) {
            $file = $this->bundlesMetadata[$name]['path'].'/config/routes.php';
            if (is_a($class, PluginBundleInterface::class, true) && is_file($file)) {
                $sources['plugin '.$name] = $this->load($file);
            }
        }

        return $sources;
    }

    /**
     * @return list<string>
     */
    private static function glob(string $pattern): array
    {
        $files = glob($pattern, \GLOB_BRACE);

        return false === $files ? [] : $files;
    }

    private function load(string $file): RouteCollection
    {
        $routes = $this->loader->load($file);

        return $routes instanceof RouteCollection ? $routes : new RouteCollection();
    }
}
