<?php

declare(strict_types=1);

namespace App\Tests\Encounter\Unit\Architecture;

use App\Plugin\Contract\PluginApiSurface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * The Deptrac rule for plugin code (ruleset Encounter_Plugin) allows the same parts of the application as
 * PluginApiSurface, the one list of what a plugin may use (#2882). Deptrac checks layers: a namespace or class
 * `App\{Context}\{Layer}\…` belongs to the layer `{Context}_{Layer}`, or to a layer that collects single classes
 * by name. The fixture API is not checked, because Deptrac does not analyse src/DataFixtures.
 */
final class DeptracPluginApiTest extends TestCase
{
    private const string RULESET = 'Encounter_Plugin';

    public function testEveryListedPartBelongsToALayerThePluginsMayUse(): void
    {
        $allowed = $this->config()['deptrac']['ruleset'][self::RULESET];
        $byName = $this->classNameLayers();

        $missing = [];
        foreach ($this->entries() as $entry) {
            $layers = [self::layerOf($entry)];
            foreach ($byName as $layer => $regex) {
                if (1 === preg_match($regex, $entry)) {
                    $layers[] = $layer;
                }
            }
            if ([] === array_intersect($layers, $allowed)) {
                $missing[] = $entry;
            }
        }

        self::assertSame([], $missing, 'Listed in PluginApiSurface, not allowed for plugins in deptrac.yaml.');
    }

    public function testEveryLayerThePluginsMayUseIsListed(): void
    {
        $entries = $this->entries();
        $byName = $this->classNameLayers();

        $unlisted = [];
        foreach ($this->config()['deptrac']['ruleset'][self::RULESET] as $layer) {
            if (isset($byName[$layer])) {
                foreach ($this->classesMatching($byName[$layer]) as $class) {
                    if (!self::covers($entries, $class)) {
                        $unlisted[] = $class;
                    }
                }

                continue;
            }

            if ([] === array_filter($entries, static fn (string $entry): bool => self::layerOf($entry) === $layer)) {
                $unlisted[] = $layer;
            }
        }

        self::assertSame([], $unlisted, 'Allowed for plugins in deptrac.yaml, not listed in PluginApiSurface.');
    }

    /** `App\Allocation\Domain\Entity\Hospital` belongs to `Allocation_Domain`. */
    private static function layerOf(string $entry): string
    {
        $parts = explode('\\', $entry);

        return $parts[1].'_'.$parts[2];
    }

    /**
     * @param list<string> $entries
     */
    private static function covers(array $entries, string $class): bool
    {
        return array_any($entries, static fn (string $entry): bool => str_ends_with($entry, '\\') ? str_starts_with($class, $entry) : $class === $entry);
    }

    /**
     * @return list<string>
     */
    private function entries(): array
    {
        return [...PluginApiSurface::HOOKS, ...PluginApiSurface::APPLICATION];
    }

    /**
     * Layers that collect single classes by a name pattern, with that pattern.
     *
     * @return array<string, string>
     */
    private function classNameLayers(): array
    {
        $layers = [];
        foreach ($this->config()['deptrac']['layers'] as $layer) {
            $collector = $layer['collectors'][0];
            if ('classNameRegex' === $collector['type'] && isset($collector['value'])) {
                $layers[$layer['name']] = $collector['value'];
            }
        }

        return $layers;
    }

    /**
     * @return list<string>
     */
    private function classesMatching(string $regex): array
    {
        $root = \dirname(__DIR__, 4).'/src';
        $classes = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file instanceof \SplFileInfo && 'php' === $file->getExtension()) {
                $class = 'App\\'.str_replace('/', '\\', substr($file->getPathname(), \strlen($root) + 1, -4));
                if (1 === preg_match($regex, $class)) {
                    $classes[] = $class;
                }
            }
        }

        return $classes;
    }

    /**
     * @return array{deptrac: array{layers: list<array{name: string, collectors: list<array{type: string, value?: string}>}>, ruleset: array<string, list<string>>}}
     */
    private function config(): array
    {
        /** @var array{deptrac: array{layers: list<array{name: string, collectors: list<array{type: string, value?: string}>}>, ruleset: array<string, list<string>>}} $config */
        $config = Yaml::parseFile(\dirname(__DIR__, 4).'/deptrac.yaml');

        return $config;
    }
}
