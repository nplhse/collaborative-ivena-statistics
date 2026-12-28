<?php

declare(strict_types=1);

namespace App\Admin\UI\Navigation;

use App\Shared\Application\Navigation\Menu\Menu;
use App\Shared\Application\Navigation\Menu\NavigationBuilder;
use App\Shared\Application\Navigation\Menu\NavigationNode;
use App\Shared\Application\Navigation\Menu\NavigationSection;
use EasyCorp\Bundle\EasyAdminBundle\Config\Menu\RouteMenuItem;
use EasyCorp\Bundle\EasyAdminBundle\Config\Menu\SubMenuItem;
use EasyCorp\Bundle\EasyAdminBundle\Config\MenuItem;
use Symfony\Contracts\Translation\TranslatableInterface;

/**
 * The entries other contexts and encounter schema plugins contribute to the back office menu (`Menu::Admin`,
 * #2698, #2719), as EasyAdmin menu items. Order and access come from the navigation tree: lower weight first, then the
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
     * The submenu "Encounter data" of the section "Data" (#2719): every entry of the group as a flat link, because
     * EasyAdmin renders two menu levels only. An entry with children adds its own link, if it has a route, and then
     * the links of its children. Null without a visible entry.
     */
    public function encounterDataSubMenu(): ?SubMenuItem
    {
        $section = $this->section(Menu::ADMIN_GROUP_ENCOUNTER_DATA);
        if (!$section instanceof NavigationSection) {
            return null;
        }

        $links = [];
        foreach ($section->nodes as $node) {
            array_push($links, ...$this->flatLinks($node));
        }

        // AdminNavigationProvider defines the group with its label.
        $label = $section->group->label;

        return [] === $links || !$label instanceof TranslatableInterface ? null : MenuItem::subMenu($label, $section->group->icon)->setSubItems($links);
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
     * @return list<RouteMenuItem>
     */
    private function flatLinks(NavigationNode $node): array
    {
        $link = $this->link($node);
        $links = $link instanceof RouteMenuItem ? [$link] : [];
        foreach ($node->children as $child) {
            array_push($links, ...$this->flatLinks($child));
        }

        return $links;
    }

    private function link(NavigationNode $node): ?RouteMenuItem
    {
        $item = $node->item;

        return null === $item->route ? null : MenuItem::linkToRoute($item->label, $item->icon, $item->route, $item->routeParameters);
    }
}
