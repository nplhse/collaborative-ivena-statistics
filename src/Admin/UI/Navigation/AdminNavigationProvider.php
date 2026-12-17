<?php

declare(strict_types=1);

namespace App\Admin\UI\Navigation;

use App\Shared\Application\Navigation\Menu\Menu;
use App\Shared\Application\Navigation\Menu\NavGroup;
use App\Shared\Application\Navigation\Menu\NavigationProviderInterface;
use App\Shared\Application\Navigation\Menu\NavItem;
use App\User\Domain\Security\UserRole;
use Symfony\Component\Routing\Exception\RouteNotFoundException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * The groups of the back office menu that other contexts and encounter schema plugins attach to (#2698). The
 * back office renders them in `DashboardController` through `ContributedAdminMenu`.
 *
 * Until the ED visit plugin contributes them itself (#2464), the MTS catalog entries of the plugin are added here
 * (#2719): linked by route name, because no context may use Encounter classes (deptrac), and only while the plugin
 * is installed.
 */
final readonly class AdminNavigationProvider implements NavigationProviderInterface
{
    /** Right after the encounter list (-100), before the entries of other plugins (0). */
    private const int MTS_CATALOG_WEIGHT = -50;

    /** @var array<string, array{label: string, route: string, icon: string}> */
    private const array MTS_CATALOG_ITEMS = [
        'mts_diagrams' => ['label' => 'menu.data.mts_catalog.diagrams', 'route' => 'app_admin_dashboard_encounter_mts_diagram_index', 'icon' => 'fas fa-diagram-project'],
        'mts_indicators' => ['label' => 'menu.data.mts_catalog.indicators', 'route' => 'app_admin_dashboard_encounter_mts_indicator_index', 'icon' => 'fas fa-list'],
    ];

    public function __construct(
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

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
        if (Menu::Admin !== $menu) {
            return [];
        }

        $items = [];
        foreach (self::MTS_CATALOG_ITEMS as $id => $item) {
            if ($this->routeExists($item['route'])) {
                $items[] = new NavItem(
                    id: $id,
                    parentId: Menu::ADMIN_GROUP_ENCOUNTER_DATA,
                    label: new TranslatableMessage($item['label'], domain: 'admin'),
                    route: $item['route'],
                    icon: $item['icon'],
                    grantedAttribute: UserRole::ADMIN,
                    weight: self::MTS_CATALOG_WEIGHT,
                );
            }
        }

        return $items;
    }

    private function routeExists(string $route): bool
    {
        try {
            $this->urlGenerator->generate($route);

            return true;
        } catch (RouteNotFoundException) {
            return false;
        }
    }
}
