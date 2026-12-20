<?php

declare(strict_types=1);

namespace App\Tests\Encounter\Unit\Architecture;

use App\Tests\Support\Plugin\PluginApiList;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * The Deptrac layer Encounter_PluginApi names the same Encounter classes as the list in plugin-api.md, the one source
 * of the plugin API (#2882). Namespace entries such as App\Encounter\Contract\ have their own layer.
 */
final class DeptracPluginApiTest extends TestCase
{
    public function testTheDeptracLayerNamesTheEncounterClassesOfThePluginApi(): void
    {
        $documented = array_values(array_filter(
            PluginApiList::entries('PHP classes and namespaces'),
            static fn (string $entry): bool => str_starts_with($entry, 'App\\Encounter\\') && !str_ends_with($entry, '\\') && !str_starts_with($entry, 'App\\Encounter\\Contract\\'),
        ));
        $regex = $this->layerRegex();

        self::assertNotSame([], $documented);
        foreach ($documented as $class) {
            self::assertMatchesRegularExpression($regex, $class, 'Listed in plugin-api.md, missing in deptrac.yaml.');
        }

        foreach ($this->encounterClasses() as $class) {
            if (1 === preg_match($regex, $class)) {
                self::assertContains($class, $documented, 'In deptrac.yaml, not listed in plugin-api.md.');
            }
        }
    }

    private function layerRegex(): string
    {
        /** @var array{deptrac: array{layers: list<array{name: string, collectors: list<array{value: string}>}>}} $config */
        $config = Yaml::parseFile(\dirname(__DIR__, 4).'/deptrac.yaml');
        foreach ($config['deptrac']['layers'] as $layer) {
            if ('Encounter_PluginApi' === $layer['name']) {
                return $layer['collectors'][0]['value'];
            }
        }

        self::fail('deptrac.yaml has no layer Encounter_PluginApi.');
    }

    /**
     * @return list<string>
     */
    private function encounterClasses(): array
    {
        $root = \dirname(__DIR__, 4).'/src/Encounter';
        $classes = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file instanceof \SplFileInfo && 'php' === $file->getExtension()) {
                $classes[] = 'App\\Encounter\\'.str_replace('/', '\\', substr($file->getPathname(), \strlen($root) + 1, -4));
            }
        }

        return $classes;
    }
}
