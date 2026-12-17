<?php

declare(strict_types=1);

namespace App\Admin\UI\Navigation;

use App\Shared\Application\Navigation\Menu\Menu;
use App\Shared\Application\Navigation\Menu\NavigationBuilder;
use App\Shared\Application\Navigation\Menu\NavigationNode;
use App\Shared\Application\Navigation\Menu\NavigationSection;
use EasyCorp\Bundle\EasyAdminBundle\Config\Menu\RouteMenuItem;
use EasyCorp\Bundle\EasyAdminBundle\Config\Menu\SectionMenuItem;
use EasyCorp\Bundle\EasyAdminBundle\Config\Menu\SubMenuItem;
use EasyCorp\Bundle\EasyAdminBundle\Config\MenuItem;

/**
 * The entries other contexts and encounter schema plugins contribute to the back office menu (`Menu::Admin`,
 * #2698), as EasyAdmin menu items. Order and access come from the navigation tree: lower weight first, then the
 * translated label; an entry without access is left out, a group without visible entry too.
 */
final readonly class ContributedAdminMenu
{
    public function __construct(
        private NavigationBuilder $navigation,
    ) {
    }

    /**
     * @return list<RouteMenuItem> links for the end of the "Data" submenu
     */
    public function dataItems(): array
    {
        $section = $this->section(Menu::ADMIN_GROUP_DATA);
        if (!$section instanceof NavigationSection) {
            return [];
        }

        $items = [];
        foreach ($section->nodes as $node) {
            $link = $this->link($node);
            if ($link instanceof RouteMenuItem) {
                $items[] = $link;
            }
        }

        return $items;
    }

    /**
     * @return list<RouteMenuItem|SectionMenuItem|SubMenuItem> the section "Encounter data" with its entries; empty
     *                                                         without a visible entry
     */
    public function encounterDataSection(): array
    {
        $section = $this->section(Menu::ADMIN_GROUP_ENCOUNTER_DATA);
        if (!$section instanceof NavigationSection) {
            return [];
        }

        $items = [MenuItem::section($section->group->label, $section->group->icon)];
        foreach ($section->nodes as $node) {
            $item = [] === $node->children ? $this->link($node) : $this->subMenu($node);
            if (null !== $item) {
                $items[] = $item;
            }
        }

        return $items;
    }

    private function section(string $groupId): ?NavigationSection
    {
        foreach ($this->navigation->build(Menu::Admin)->sections as $section) {
            if ($groupId === $section->group->id) {
                return $section;
            }
        }

        return null;
    }

    /**
     * EasyAdmin renders two menu levels only, so the children of a child are left out.
     */
    private function subMenu(NavigationNode $node): ?SubMenuItem
    {
        $links = [];
        foreach ($node->children as $child) {
            $link = $this->link($child);
            if ($link instanceof RouteMenuItem) {
                $links[] = $link;
            }
        }

        return [] === $links ? null : MenuItem::subMenu($node->item->label, $node->item->icon)->setSubItems($links);
    }

    private function link(NavigationNode $node): ?RouteMenuItem
    {
        $item = $node->item;

        return null === $item->route ? null : MenuItem::linkToRoute($item->label, $item->icon, $item->route, $item->routeParameters);
    }
}
