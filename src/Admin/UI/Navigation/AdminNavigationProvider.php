<?php

declare(strict_types=1);

namespace App\Admin\UI\Navigation;

use App\Shared\Application\Navigation\Menu\Menu;
use App\Shared\Application\Navigation\Menu\NavGroup;
use App\Shared\Application\Navigation\Menu\NavigationProviderInterface;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * The groups of the back office menu that other contexts and encounter schema plugins attach to (#2698). The
 * back office renders them in `DashboardController` through `ContributedAdminMenu`.
 */
final readonly class AdminNavigationProvider implements NavigationProviderInterface
{
    #[\Override]
    public function groups(Menu $menu): array
    {
        if (Menu::Admin !== $menu) {
            return [];
        }

        return [
            new NavGroup(Menu::ADMIN_GROUP_DATA),
            new NavGroup(Menu::ADMIN_GROUP_ENCOUNTER_DATA, new TranslatableMessage('menu.section.encounter_data', domain: 'admin'), icon: 'fas fa-stethoscope'),
        ];
    }

    #[\Override]
    public function items(Menu $menu): array
    {
        return [];
    }
}
