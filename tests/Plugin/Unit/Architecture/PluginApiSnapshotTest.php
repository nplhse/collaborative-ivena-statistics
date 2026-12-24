<?php

declare(strict_types=1);

namespace App\Tests\Plugin\Unit\Architecture;

use App\Plugin\Contract\PluginApiSurface;
use App\Tests\Support\Plugin\PluginApiSignatures;
use PHPUnit\Framework\TestCase;
use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;

/**
 * The signatures of the plugin API (PluginApiSurface::HOOKS and the Twig components of the Shared context) equal the
 * committed snapshot (#2883). A difference is a change of the plugin API: write the snapshot again with
 * `PLUGIN_API_SNAPSHOT_UPDATE=1`, add an entry to the changelog of docs/02-architecture/plugin-api.md and decide
 * there whether the change is compatible.
 */
final class PluginApiSnapshotTest extends TestCase
{
    private const string SNAPSHOT = __DIR__.'/plugin-api.snapshot';

    public function testThePluginApiEqualsTheSnapshot(): void
    {
        $actual = implode("\n", $this->signatures())."\n";

        if ('1' === getenv('PLUGIN_API_SNAPSHOT_UPDATE')) {
            file_put_contents(self::SNAPSHOT, $actual);
        }

        self::assertFileExists(self::SNAPSHOT);
        self::assertSame(
            file_get_contents(self::SNAPSHOT),
            $actual,
            'The plugin API changed. If that is intended, run the test with PLUGIN_API_SNAPSHOT_UPDATE=1 and add a changelog entry to docs/02-architecture/plugin-api.md.',
        );
    }

    /**
     * @return list<string>
     */
    private function signatures(): array
    {
        $source = \dirname(__DIR__, 4).'/src';

        return [
            ...PluginApiSignatures::ofEntries(PluginApiSurface::HOOKS, $source),
            ...PluginApiSignatures::ofComponents($this->sharedComponents($source)),
        ];
    }

    /**
     * @return list<class-string>
     */
    private function sharedComponents(string $source): array
    {
        $folder = $source.'/Shared/UI/Twig/Components';
        $classes = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if (!$file instanceof \SplFileInfo || 'php' !== $file->getExtension()) {
                continue;
            }
            $path = substr($file->getPathname(), \strlen($folder) + 1, -4);
            if (\in_array(str_replace('/', ':', $path), PluginApiSurface::EXCLUDED_COMPONENTS, true)) {
                continue;
            }
            $class = 'App\Shared\UI\Twig\Components\\'.str_replace('/', '\\', $path);
            if (class_exists($class) && [] !== new \ReflectionClass($class)->getAttributes(AsTwigComponent::class)) {
                $classes[] = $class;
            }
        }

        sort($classes);

        return $classes;
    }
}
