<?php

declare(strict_types=1);

namespace App\Tests\Shared\Unit\Infrastructure\Plugin;

use App\Kernel;
use App\Shared\Infrastructure\Plugin\PluginApiCheck;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The plugin API check when the container is built (ADR 057, "Plugin API version").
 */
final class PluginApiCheckTest extends TestCase
{
    public function testTheKernelAndComposerJsonNameTheSameApiVersion(): void
    {
        /** @var array{provide: array<string, string>} $composer */
        $composer = json_decode((string) file_get_contents(\dirname(__DIR__, 5).'/composer.json'), true, flags: \JSON_THROW_ON_ERROR);

        self::assertSame(Kernel::PLUGIN_API_VERSION, $composer['provide'][PluginApiCheck::PACKAGE]);
    }

    #[DataProvider('compatibleRanges')]
    public function testACompatibleRangeIsAccepted(string $range): void
    {
        $incompatible = PluginApiCheck::incompatible([$this->plugin($range)], '1.2.0');

        self::assertSame([], $incompatible);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function compatibleRanges(): iterable
    {
        yield 'same major, lower minor' => ['^1.0'];
        yield 'same minor' => ['^1.2'];
    }

    #[DataProvider('incompatibleRanges')]
    public function testAnIncompatibleRangeIsNamed(string $range): void
    {
        $incompatible = PluginApiCheck::incompatible([$this->plugin($range)], '1.2.0');

        self::assertSame([\sprintf('The plugin acme/plugin requires the plugin API %s, but the application provides 1.2.0.', $range)], $incompatible);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function incompatibleRanges(): iterable
    {
        yield 'higher major' => ['^2.0'];
        yield 'higher minor' => ['^1.3'];
    }

    public function testAPackageWithoutTheApiRequirementIsNoPlugin(): void
    {
        $incompatible = PluginApiCheck::incompatible([['name' => 'acme/library', 'require' => ['php' => '>=8.5']], ['name' => 'acme/bare']], '1.2.0');

        self::assertSame([], $incompatible);
    }

    public function testAnIncompatiblePluginStopsTheBuild(): void
    {
        $file = $this->installedJson([$this->plugin('^1.0'), $this->plugin('^2.0', 'acme/other')]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('The plugin acme/other requires the plugin API ^2.0, but the application provides 1.2.0.');

        try {
            PluginApiCheck::assertCompatible($file, '1.2.0');
        } finally {
            unlink($file);
        }
    }

    public function testCompatiblePluginsPass(): void
    {
        $file = $this->installedJson([$this->plugin('^1.0')]);

        try {
            PluginApiCheck::assertCompatible($file, '1.2.0');
        } finally {
            unlink($file);
        }

        $this->addToAssertionCount(1);
    }

    public function testMissingMetadataStopsTheBuild(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('cannot be read');

        PluginApiCheck::assertCompatible(sys_get_temp_dir().'/missing-installed.json', '1.2.0');
    }

    /**
     * @return array{name: string, require: array<string, string>}
     */
    private function plugin(string $range, string $name = 'acme/plugin'): array
    {
        return ['name' => $name, 'require' => [PluginApiCheck::PACKAGE => $range]];
    }

    /**
     * @param list<array{name: string, require: array<string, string>}> $packages
     */
    private function installedJson(array $packages): string
    {
        $file = tempnam(sys_get_temp_dir(), 'installed');
        file_put_contents($file, json_encode(['packages' => $packages, 'dev' => true], \JSON_THROW_ON_ERROR));

        return $file;
    }
}
