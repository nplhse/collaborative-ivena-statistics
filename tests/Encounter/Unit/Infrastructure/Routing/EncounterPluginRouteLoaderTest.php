<?php

declare(strict_types=1);

namespace App\Tests\Encounter\Unit\Infrastructure\Routing;

use App\Encounter\Contract\Plugin\EncounterPluginBundleInterface;
use App\Encounter\Infrastructure\Routing\EncounterPluginRouteLoader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Routes of the encounter schema plugins: only marked bundles with a route file contribute.
 */
final class EncounterPluginRouteLoaderTest extends TestCase
{
    #[DataProvider('types')]
    public function testSupportsOnlyItsType(string $type, bool $expected): void
    {
        $loader = new EncounterPluginRouteLoader([], []);

        $supports = $loader->supports('.', $type);

        self::assertSame($expected, $supports);
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function types(): iterable
    {
        yield 'its own type' => ['encounter_plugins', true];
        yield 'another type' => ['attribute', false];
    }

    public function testSkipsUnmarkedBundlesAndMarkedBundlesWithoutRouteFile(): void
    {
        $marked = new class implements EncounterPluginBundleInterface {};
        $loader = new EncounterPluginRouteLoader(
            ['MarkedBundle' => $marked::class, 'OtherBundle' => \stdClass::class],
            [
                'MarkedBundle' => ['path' => '/non-existent/encounter-plugin-bundle', 'namespace' => 'Marked'],
                'OtherBundle' => ['path' => __DIR__, 'namespace' => 'Other'],
            ],
        );

        $routes = $loader->load('.', 'encounter_plugins');

        self::assertCount(0, $routes);
    }
}
