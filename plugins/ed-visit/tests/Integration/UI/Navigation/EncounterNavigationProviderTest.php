<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Tests\Integration\UI\Navigation;

use App\Shared\Application\Navigation\Menu\Menu;
use App\Shared\Application\Navigation\Menu\NavItem;
use App\User\Domain\Security\UserRole;
use Cois\Plugin\EdVisit\UI\Navigation\EncounterNavigationProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Routing\RouterInterface;

/**
 * The MTS diagrams and indicators are entries of the encounter data in the back office (#2698, #2719), for
 * administrators, and link to existing pages.
 */
final class EncounterNavigationProviderTest extends KernelTestCase
{
    public function testTheMtsCatalogIsPartOfTheEncounterDataOfTheBackOffice(): void
    {
        self::bootKernel();
        $router = self::getContainer()->get(RouterInterface::class);
        self::assertInstanceOf(RouterInterface::class, $router);

        $items = new EncounterNavigationProvider()->items(Menu::Admin);

        self::assertSame(['mts-diagrams', 'mts-indicators'], array_map(static fn (NavItem $item): string => $item->id, $items));
        foreach ($items as $item) {
            self::assertSame(Menu::ADMIN_GROUP_ENCOUNTER_DATA, $item->parentId);
            self::assertSame(UserRole::ADMIN, $item->grantedAttribute);
            self::assertNotNull($item->route);
            self::assertNotNull($router->getRouteCollection()->get($item->route), $item->route);
        }
    }
}
