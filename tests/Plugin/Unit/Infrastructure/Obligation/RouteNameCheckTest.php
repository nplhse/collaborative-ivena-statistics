<?php

declare(strict_types=1);

namespace App\Tests\Plugin\Unit\Infrastructure\Obligation;

use App\Plugin\Infrastructure\Obligation\RouteNameCheck;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

final class RouteNameCheckTest extends TestCase
{
    public function testARouteNameInTwoSourcesIsAProblem(): void
    {
        $problems = RouteNameCheck::duplicates([
            'core file config/routes/attributes.php' => $this->routes('app_home', 'app_tools'),
            'plugin AcmeBundle' => $this->routes('acme_list', 'app_tools'),
            'plugin OtherBundle' => $this->routes('other_list'),
        ]);

        self::assertSame(['The route name "app_tools" is defined in core file config/routes/attributes.php and plugin AcmeBundle.'], $problems);
    }

    public function testDistinctRouteNamesAreNoProblem(): void
    {
        self::assertSame([], RouteNameCheck::duplicates([
            'core file config/routes/attributes.php' => $this->routes('app_home'),
            'plugin AcmeBundle' => $this->routes('acme_list'),
        ]));
    }

    private function routes(string ...$names): RouteCollection
    {
        $routes = new RouteCollection();
        foreach ($names as $name) {
            $routes->add($name, new Route('/'.$name));
        }

        return $routes;
    }
}
