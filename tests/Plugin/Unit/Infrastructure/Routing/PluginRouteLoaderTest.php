<?php

declare(strict_types=1);

namespace App\Tests\Plugin\Unit\Infrastructure\Routing;

use App\Plugin\Contract\PluginBundleInterface;
use App\Plugin\Infrastructure\Routing\PluginRouteLoader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatableInterface;

/**
 * Routes of the plugins: only marked bundles with a route file contribute (ADR 057).
 */
final class PluginRouteLoaderTest extends TestCase
{
    #[DataProvider('types')]
    public function testSupportsOnlyItsType(string $type, bool $expected): void
    {
        $loader = new PluginRouteLoader([], []);

        $supports = $loader->supports('.', $type);

        self::assertSame($expected, $supports);
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function types(): iterable
    {
        yield 'its own type' => ['plugins', true];
        yield 'another type' => ['attribute', false];
    }

    public function testSkipsUnmarkedBundlesAndMarkedBundlesWithoutRouteFile(): void
    {
        $marked = new class implements PluginBundleInterface {
            public static function pluginKey(): string
            {
                return 'marked';
            }

            public static function dataTables(): array
            {
                return [];
            }

            public static function displayName(): TranslatableInterface
            {
                return new TranslatableMessage('plugin');
            }
        };
        $loader = new PluginRouteLoader(
            ['MarkedBundle' => $marked::class, 'OtherBundle' => \stdClass::class],
            [
                'MarkedBundle' => ['path' => '/non-existent/plugin-bundle', 'namespace' => 'Marked'],
                'OtherBundle' => ['path' => __DIR__, 'namespace' => 'Other'],
            ],
        );

        $routes = $loader->load('.', 'plugins');

        self::assertCount(0, $routes);
    }
}
