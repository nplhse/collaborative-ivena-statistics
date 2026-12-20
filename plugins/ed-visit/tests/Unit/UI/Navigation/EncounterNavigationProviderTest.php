<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Tests\Unit\UI\Navigation;

use App\Shared\Application\Navigation\Menu\Menu;
use App\Shared\Application\Navigation\Menu\NavItem;
use App\User\Domain\Security\UserRole;
use Cois\Plugin\EdVisit\UI\Navigation\EncounterNavigationProvider;
use PHPUnit\Framework\TestCase;

/**
 * The MTS diagrams and indicators are entries of the encounter data in the back office (#2698, #2719), for
 * administrators. That every menu route exists is checked for all menus by the navigation inspector.
 */
final class EncounterNavigationProviderTest extends TestCase
{
    public function testTheMtsCatalogIsPartOfTheEncounterDataOfTheBackOffice(): void
    {
        $items = new EncounterNavigationProvider()->items(Menu::Admin);

        self::assertSame(['mts-diagrams', 'mts-indicators'], array_map(static fn (NavItem $item): string => $item->id, $items));
        foreach ($items as $item) {
            self::assertSame(Menu::ADMIN_GROUP_ENCOUNTER_DATA, $item->parentId);
            self::assertSame(UserRole::ADMIN, $item->grantedAttribute);
            self::assertNotNull($item->route);
        }
    }
}
