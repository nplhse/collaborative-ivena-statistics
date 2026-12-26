<?php

declare(strict_types=1);

namespace App\Tests\Plugin\Unit\Infrastructure;

use App\Kernel;
use App\Plugin\Infrastructure\PluginApiCheck;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\DoesNotPerformAssertions;
use PHPUnit\Framework\TestCase;

/**
 * The plugin API check when the container is built (ADR 057, "Plugin API version"), and the versions a plugin
 * requires: the plugin API and the application (#2884).
 */
final class PluginApiCheckTest extends TestCase
{
    public function testTheKernelAndComposerJsonNameTheSameApiVersion(): void
    {
        self::assertSame(Kernel::PLUGIN_API_VERSION, self::composerJson()['provide'][PluginApiCheck::PACKAGE]);
    }

    /** Plugins require the application package with a range, so Composer must know the application version. */
    public function testComposerJsonNamesTheApplicationVersionOfTheKernelWithoutItsPrefix(): void
    {
        self::assertSame('v'.self::composerJson()['version'], Kernel::APP_VERSION);
    }

    /** Three numbers and an optional pre-release `-alpha`, `-beta` or `-rc` with an optional number, for example 0.5.0. */
    public function testTheApplicationVersionFollowsSemanticVersioning(): void
    {
        self::assertMatchesRegularExpression('/^(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)(-(alpha|beta|rc)(\.?[1-9]\d*)?)?$/', self::composerJson()['version']);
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

    #[DoesNotPerformAssertions]
    public function testCompatiblePluginsPass(): void
    {
        $file = $this->installedJson([$this->plugin('^1.0')]);

        try {
            PluginApiCheck::assertCompatible($file, '1.2.0');
        } finally {
            unlink($file);
        }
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

    /**
     * @return array{version: string, provide: array<string, string>}
     */
    private static function composerJson(): array
    {
        /** @var array{version: string, provide: array<string, string>} $composer */
        $composer = json_decode((string) file_get_contents(\dirname(__DIR__, 4).'/composer.json'), true, flags: \JSON_THROW_ON_ERROR);

        return $composer;
    }
}
