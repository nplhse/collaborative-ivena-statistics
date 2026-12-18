<?php

declare(strict_types=1);

use App\Plugin\Infrastructure\Routing\PluginRouteLoader;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

// Routes of enabled plugin bundles (ADR 057), imported from each bundle's config/routes.php.
return static function (RoutingConfigurator $routes): void {
    $routes->import('.', PluginRouteLoader::TYPE);
};
