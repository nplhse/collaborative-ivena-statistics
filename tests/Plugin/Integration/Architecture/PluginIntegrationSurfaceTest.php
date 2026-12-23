<?php

declare(strict_types=1);

namespace App\Tests\Plugin\Integration\Architecture;

use App\Plugin\Contract\PluginApiSurface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Twig\Environment;
use Twig\Extension\AttributeExtension;

/**
 * Plugins use only the integration surface listed in PluginApiSurface (ADR 057): templates, Twig
 * components, Twig functions and filters, routes and container parameters of the application. Only literal names
 * are found; a name composed at runtime is not checked.
 */
final class PluginIntegrationSurfaceTest extends KernelTestCase
{
    /** The test bundles; the shipped plugins are the folders in `plugins/`. */
    private const string TEST_BUNDLES = '/tests/Fixtures/Plugin';

    /** Folders of a plugin that hold code and templates. */
    private const array CODE = ['src', 'templates', 'config'];

    /** Classes of the plugins; their Twig extensions are their own. */
    private const array PLUGIN_NAMESPACES = ['Cois\\Plugin\\', 'App\\Tests\\'];

    /** @var list<string>|null */
    private ?array $pluginRoutes = null;

    /** @var list<string>|null */
    private ?array $pluginAdminRoutes = null;

    public function testPluginsUseOnlyListedTemplatesOfTheApplication(): void
    {
        $contexts = array_map(static fn (string $dir): string => basename(\dirname($dir, 3)), glob($this->root().'/src/*/UI/Twig/templates', \GLOB_ONLYDIR) ?: []);
        $listed = PluginApiSurface::TEMPLATES;

        $violations = [];
        foreach ($this->references('/\'(@([A-Z][A-Za-z]+)\/[^\']+)\'/', ['twig', 'php']) as [$file, $match]) {
            if (\in_array($match[2], $contexts, true) && !array_any($listed, static fn (string $entry): bool => fnmatch($entry, $match[1]))) {
                $violations[] = $file.': '.$match[1];
            }
        }

        self::assertContains('Shared', $contexts);
        self::assertSame([], array_values(array_unique($violations)));
        self::assertSame([], array_values(array_filter($listed, fn (string $entry): bool => [] === $this->templatesMatching($entry))), 'Listed templates that do not exist.');
    }

    public function testPluginsUseOnlySharedTwigComponents(): void
    {
        $violations = [];
        foreach ($this->references('/<twig:([A-Z][A-Za-z:]*)|component\(\s*\'([A-Z][A-Za-z:]*)\'/', ['twig']) as [$file, $match]) {
            $name = '' !== $match[1] ? $match[1] : $match[2];
            $shared = is_file($this->root().'/src/Shared/UI/Twig/Components/'.str_replace(':', '/', $name).'.php');
            if (!$shared) {
                $violations[] = $file.': '.$name;
            }
        }

        self::assertSame([], array_values(array_unique($violations)));
    }

    public function testPluginsUseOnlyListedTwigFunctionsAndFiltersOfTheApplication(): void
    {
        $application = $this->applicationTwigNames();
        $listed = PluginApiSurface::TWIG_FUNCTIONS;

        $violations = [];
        foreach ($this->references('/(?<![\w.])([a-z_][a-z0-9_]*)\s*\(|\|\s*([a-z_][a-z0-9_]*)/', ['twig']) as [$file, $match]) {
            $name = '' !== $match[1] ? $match[1] : ($match[2] ?? '');
            if (\in_array($name, $application, true) && !\in_array($name, $listed, true)) {
                $violations[] = $file.': '.$name;
            }
        }

        self::assertNotEmpty($application);
        self::assertSame([], array_values(array_unique($violations)));
        self::assertSame([], array_values(array_diff($listed, $application)), 'Listed Twig functions and filters that do not exist.');
    }

    public function testPluginsUseOnlyListedRoutesOfTheApplication(): void
    {
        $pattern = '/(?:path|url|redirectToRoute|generateUrl|->generate)\(\s*\'([a-z][a-z0-9_.]*)\'|\'route\'\s*=>\s*\'([a-z][a-z0-9_.]*)\'|route:\s*\'([a-z][a-z0-9_.]*)\'/';

        $violations = [];
        foreach ($this->references($pattern, ['twig', 'php']) as [$file, $match]) {
            $name = implode('', \array_slice($match, 1));
            if (!\in_array($name, PluginApiSurface::ROUTES, true) && !$this->isPluginRoute($name)) {
                $violations[] = $file.': '.$name;
            }
        }

        self::assertSame([], array_values(array_unique($violations)));
    }

    /** Parameters of the application start with `app.`; those of Symfony (`kernel.*`) and of a plugin (`ed_visit.*`) do not. */
    public function testPluginsUseOnlyListedParametersOfTheApplication(): void
    {
        $container = self::getContainer();
        $listed = PluginApiSurface::PARAMETERS;
        $pattern = '/param:\s*\'([a-z][a-z0-9_.]*)\'|getParameter\(\s*\'([a-z][a-z0-9_.]*)\'|%([a-z][a-z0-9_]*\.[a-z0-9_.]+)%/';

        $violations = [];
        foreach ($this->references($pattern, ['php', 'yaml']) as [$file, $match]) {
            $name = implode('', \array_slice($match, 1));
            if (!str_starts_with($name, 'app.') || \in_array($name, $listed, true)) {
                continue;
            }
            $violations[] = $file.': '.$name;
        }

        foreach ($listed as $name) {
            self::assertTrue($container->hasParameter($name), $name);
        }
        self::assertSame([], array_values(array_unique($violations)));
    }

    /**
     * Whether a plugin defines the route: with `#[Route]` (a literal name or the constant `ROUTE`), or with the
     * `#[AdminRoute]` of a CRUD controller, whose name EasyAdmin puts between the dashboard and the action.
     */
    private function isPluginRoute(string $name): bool
    {
        $this->pluginRoutes ??= array_map(
            static fn (array $reference): string => implode('', \array_slice($reference[1], 1)),
            $this->references('/#\[Route\([^\]]*?\bname:\s*\'([a-z0-9_]+)\'|const string ROUTE\s*=\s*\'([a-z0-9_]+)\'/', ['php']),
        );
        $this->pluginAdminRoutes ??= array_map(
            static fn (array $reference): string => 'app_admin_dashboard_'.$reference[1][1].'_',
            $this->references('/#\[AdminRoute\([^\]]*?\bname:\s*\'([a-z0-9_]+)\'/', ['php']),
        );

        return \in_array($name, $this->pluginRoutes, true)
            || array_any($this->pluginAdminRoutes, static fn (string $prefix): bool => str_starts_with($name, $prefix));
    }

    /**
     * Every match of the pattern in the plugin files of the given types, with the file relative to the project.
     *
     * @param list<string> $extensions
     *
     * @return list<array{string, array<int, string>}>
     */
    private function references(string $pattern, array $extensions): array
    {
        $references = [];
        foreach ($this->files($extensions) as $file) {
            preg_match_all($pattern, $this->withoutComments($file), $matches, \PREG_SET_ORDER | \PREG_UNMATCHED_AS_NULL);
            foreach ($matches as $match) {
                $references[] = [substr($file, \strlen($this->root())), array_map(static fn (?string $part): string => $part ?? '', $match)];
            }
        }

        return $references;
    }

    /**
     * @param list<string> $extensions
     *
     * @return list<string>
     */
    private function files(array $extensions): array
    {
        $files = [];
        $plugins = glob($this->root().'/plugins/*', \GLOB_ONLYDIR) ?: [];
        foreach ([...$plugins, $this->root().self::TEST_BUNDLES] as $base) {
            $folders = $this->root().self::TEST_BUNDLES === $base ? [$base] : array_map(static fn (string $folder): string => $base.'/'.$folder, self::CODE);
            foreach (array_filter($folders, is_dir(...)) as $folder) {
                foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS)) as $file) {
                    if ($file instanceof \SplFileInfo && \in_array($file->getExtension(), $extensions, true)) {
                        $files[] = $file->getPathname();
                    }
                }
            }
        }

        sort($files);

        return $files;
    }

    private function withoutComments(string $file): string
    {
        $source = (string) file_get_contents($file);

        return match (pathinfo($file, \PATHINFO_EXTENSION)) {
            'php' => implode('', array_map(
                static fn (array|string $token): string => \is_string($token) ? $token : (\in_array($token[0], [\T_COMMENT, \T_DOC_COMMENT], true) ? '' : $token[1]),
                token_get_all($source),
            )),
            'twig' => (string) preg_replace('/\{#.*?#\}/s', '', $source),
            'yaml' => (string) preg_replace('/(^|\s)#.*$/m', '$1', $source),
            default => $source,
        };
    }

    /**
     * The template files of the application that a list entry such as `@Shared/_macros/*` covers.
     *
     * @return list<string>
     */
    private function templatesMatching(string $entry): array
    {
        [$context, $path] = explode('/', substr($entry, 1), 2);
        $base = $this->root().'/src/'.$context.'/UI/Twig/templates/';
        $files = [];
        if (is_dir($base)) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS)) as $file) {
                if ($file instanceof \SplFileInfo && fnmatch($path, substr($file->getPathname(), \strlen($base)))) {
                    $files[] = $file->getPathname();
                }
            }
        }

        return $files;
    }

    /**
     * Names of the Twig functions and filters that classes of the application define; those of the plugins, Symfony,
     * Twig and the UX packages are left out.
     *
     * @return list<string>
     */
    private function applicationTwigNames(): array
    {
        $names = [];
        foreach (self::getContainer()->get(Environment::class)->getExtensions() as $extension) {
            $owner = $extension instanceof AttributeExtension ? $extension->getClass() : $extension::class;
            if (!str_starts_with($owner, 'App\\') || array_any(self::PLUGIN_NAMESPACES, static fn (string $namespace): bool => str_starts_with($owner, $namespace))) {
                continue;
            }
            foreach ([...$extension->getFunctions(), ...$extension->getFilters()] as $callable) {
                $names[] = $callable->getName();
            }
        }

        return array_values(array_unique($names));
    }

    private function root(): string
    {
        return \dirname(__DIR__, 4);
    }
}
