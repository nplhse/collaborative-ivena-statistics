<?php

declare(strict_types=1);

namespace App\Tests\Notification\Doubles;

use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * A URL generator over the few routes notification views and toasts link to, without a kernel.
 */
final class NotificationRoutes
{
    public static function urlGenerator(): UrlGeneratorInterface
    {
        $routes = new RouteCollection();
        $routes->add('app_notification_index', new Route('/notifications'));
        $routes->add('app_notification_open', new Route('/notifications/{id}/open', requirements: ['id' => '\d+']));
        $routes->add('app_import_index', new Route('/import'));
        $routes->add('app_settings_notifications', new Route('/settings/notifications'));

        return new UrlGenerator($routes, new RequestContext());
    }
}
