<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Plugin\InpatientStay;

use App\Shared\Application\Navigation\Menu\Menu;
use App\Shared\Application\Navigation\Menu\NavigationProviderInterface;
use App\Shared\Application\Navigation\Menu\NavItem;
use App\User\Domain\Security\UserRole;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * The test plugin's entries in the back office menu (#2698): a submenu in "Encounter data" and a link at the end
 * of the "Data" submenu to its statistics page (a route marks at most one entry per menu).
 */
final readonly class InpatientStayAdminNavigation implements NavigationProviderInterface
{
    #[\Override]
    public function groups(Menu $menu): array
    {
        return [];
    }

    #[\Override]
    public function items(Menu $menu): array
    {
        if (Menu::Admin !== $menu) {
            return [];
        }

        $label = new TranslatableMessage('inpatient_stay_test.statistics.title', [], 'inpatient_stay_test');

        return [
            new NavItem(id: 'inpatient-stays', parentId: Menu::ADMIN_GROUP_ENCOUNTER_DATA, label: $label, icon: 'fas fa-bed', grantedAttribute: UserRole::ADMIN),
            new NavItem(id: 'inpatient-stays-list', parentId: 'inpatient-stays', label: $label, route: 'app_explore_inpatient_stays', icon: 'fas fa-list', grantedAttribute: UserRole::ADMIN),
            new NavItem(id: 'inpatient-stays-data', parentId: Menu::ADMIN_GROUP_DATA, label: $label, route: 'app_stats_inpatient_stays', icon: 'fas fa-bed', grantedAttribute: UserRole::ADMIN),
        ];
    }
}
