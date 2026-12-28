<?php

declare(strict_types=1);

namespace App\Tests\Shared\Unit\UI\Http;

use App\Allocation\Domain\Entity\Allocation;
use App\Allocation\UI\Http\Controller\Allocations\ListAllocationsController;
use App\Allocation\UI\Http\Controller\Allocations\ShowAllocationController;
use App\Shared\UI\Http\Controller\OpensByIdTargets;
use App\User\Domain\Entity\User;
use App\User\UI\Http\Controller\Explore\ShowUserController;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\ConfigCacheFactory;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Routing\Loader\ClosureLoader;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Routing\Router;

/**
 * An Explore detail route marked with #[OpensById] opens an object by its numeric ID (#1354); the type map is written
 * by cache:warmup (#2212).
 */
final class OpensByIdTargetsTest extends TestCase
{
    private string $dir;

    private int $routerReads = 0;

    #[\Override]
    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/opens_by_id_targets_test_'.bin2hex(random_bytes(4));
    }

    #[\Override]
    protected function tearDown(): void
    {
        new Filesystem()->remove($this->dir);
    }

    public function testAMarkedDetailRouteIsTheTargetOfItsType(): void
    {
        $target = $this->targets()->find('allocation');

        self::assertSame('app_explore_allocation_show', $target?->route);
        self::assertSame(Allocation::class, $target->entity);
        self::assertSame('id', $target->parameter);
    }

    public function testThePathVariableIsTheParameter(): void
    {
        $target = $this->targets()->find('user');

        self::assertSame(User::class, $target?->entity);
        self::assertSame('username', $target->parameter);
    }

    public function testADetailRouteWithoutTheAttributeIsNoTarget(): void
    {
        self::assertNull($this->targets()->find('unmarked'));
    }

    public function testAnUnknownTypeIsNoTarget(): void
    {
        self::assertNull($this->targets()->find('unknown'));
    }

    public function testAfterTheCacheWarmupNoLookupReadsTheRoutes(): void
    {
        $this->targets()->warmUp($this->dir);
        $this->routerReads = 0;

        $this->targets()->find('allocation');

        self::assertSame(0, $this->routerReads);
    }

    private function targets(): OpensByIdTargets
    {
        $router = new Router(new ClosureLoader(), function (): RouteCollection {
            ++$this->routerReads;
            $routes = new RouteCollection();
            $routes->add('app_explore_allocation_show', new Route('/explore/allocation/{id}', ['_controller' => ShowAllocationController::class.'::index']));
            $routes->add('app_explore_user_show', new Route('/explore/user/{username}', ['_controller' => ShowUserController::class]));
            $routes->add('app_explore_unmarked_show', new Route('/explore/unmarked/{id}', ['_controller' => ListAllocationsController::class]));

            return $routes;
        });

        return new OpensByIdTargets($router, new ConfigCacheFactory(false), $this->dir);
    }
}
