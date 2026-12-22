<?php

declare(strict_types=1);

namespace App\Tests\Plugin\Integration\Security;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Every route of a plugin (route type `plugins`, ADR 057) checks access with #[IsGranted] on its controller class or
 * method. The check does not rely on the URL prefixes of `access_control` in `security.yaml`: a plugin route outside
 * them would be public (#2907). Route names are checked by `app:plugin:status --strict` (#2893).
 */
final class PluginRouteAccessTest extends KernelTestCase
{
    /**
     * Plugin routes that are public on purpose, by route name, with the reason.
     */
    private const array PUBLIC_ROUTES = [
        // The offline data preparation tool loads the MTS catalog from another origin (CORS `*`), without a session.
        'app_encounter_data_prep_mts_catalog' => 'MTS catalog for the data preparation tool',
    ];

    public function testEveryPluginRouteChecksAccess(): void
    {
        $routes = $this->pluginRoutes();

        $unchecked = [];
        foreach ($routes as $name => $route) {
            if (!\array_key_exists($name, self::PUBLIC_ROUTES) && !$this->checksAccess($route)) {
                $unchecked[] = $name.' ('.$this->controller($route).')';
            }
        }

        self::assertNotCount(0, $routes);
        self::assertSame([], $unchecked, 'Add #[IsGranted] to the controller, or list the route in PUBLIC_ROUTES with a reason.');
    }

    public function testThePublicRoutesAreStillPluginRoutes(): void
    {
        self::assertSame([], array_values(array_diff(array_keys(self::PUBLIC_ROUTES), array_keys($this->pluginRoutes()->all()))));
    }

    private function pluginRoutes(): RouteCollection
    {
        $loader = self::getContainer()->get('routing.loader');
        self::assertInstanceOf(LoaderInterface::class, $loader);
        $projectDir = self::getContainer()->getParameter('kernel.project_dir');
        self::assertIsString($projectDir);

        $routes = $loader->load($projectDir.'/config/routes/plugins.php');
        self::assertInstanceOf(RouteCollection::class, $routes);

        return $routes;
    }

    private function checksAccess(Route $route): bool
    {
        [$class, $method] = explode('::', $this->controller($route)) + [1 => '__invoke'];
        self::assertTrue(class_exists($class), $class);
        $reflection = new \ReflectionClass($class);

        return [] !== $reflection->getAttributes(IsGranted::class, \ReflectionAttribute::IS_INSTANCEOF)
            || [] !== $reflection->getMethod($method)->getAttributes(IsGranted::class, \ReflectionAttribute::IS_INSTANCEOF);
    }

    private function controller(Route $route): string
    {
        $controller = $route->getDefault('_controller');
        self::assertIsString($controller);

        return $controller;
    }
}
