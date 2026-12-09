<?php

declare(strict_types=1);

namespace App\Shared\UI\Twig\Components;

use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;

/**
 * In-page navigation between the sections of one page (#954): tabs or a grouped list from a breakpoint upward, a
 * dropdown that names the active entry below it. Server-rendered, no custom JavaScript.
 *
 * With fewer than {@see self::DROPDOWN_MIN_ITEMS} entries the tabs or list are shown at every width.
 */
#[AsTwigComponent(name: 'SectionNav', template: '@Shared/components/SectionNav.html.twig')]
final class SectionNav
{
    public const int DROPDOWN_MIN_ITEMS = 3;

    /**
     * Entries in display order. `label` is display text; `group` starts a new titled group in the list variant and in
     * the dropdown; `badge` is a count shown after the label; `attr` adds attributes to the link (for example `data-turbo-frame`).
     *
     * @var list<array{label: string, url: string, active?: bool, testId?: string, group?: string, badge?: int|string, badgeTestId?: string, attr?: array<string, string>}>
     */
    public array $items = [];

    /** `tabs` (a tab bar) or `list` (a grouped list group, for side menus). */
    public string $variant = 'tabs';

    /** Accessible name of the navigation (also read before the active entry on the dropdown button). */
    public string $label = '';

    /** Optional visible caption above the dropdown, e.g. the menu title of a side menu. */
    public ?string $caption = null;

    /** Bootstrap breakpoint from which the tabs or list are shown instead of the dropdown. */
    public string $breakpoint = 'md';

    public ?string $testId = null;

    /** Wraps the list variant in a card from the breakpoint upward (side menus outside a card). */
    public bool $card = false;

    /** Extra classes on the tab bar (`ul.nav`). */
    public ?string $navClass = null;

    public function getCollapses(): bool
    {
        return \count($this->items) >= self::DROPDOWN_MIN_ITEMS;
    }

    /**
     * @return array{label: string, url: string, active?: bool, testId?: string, group?: string, badge?: int|string, badgeTestId?: string, attr?: array<string, string>}|null
     */
    public function getActiveItem(): ?array
    {
        foreach ($this->items as $item) {
            if ($item['active'] ?? false) {
                return $item;
            }
        }

        return null;
    }

    /**
     * Entries in their groups, in display order; entries before the first `group` form an untitled group.
     *
     * @return list<array{title: ?string, items: list<array{label: string, url: string, active?: bool, testId?: string, group?: string, badge?: int|string, badgeTestId?: string, attr?: array<string, string>}>}>
     */
    public function getGroups(): array
    {
        $groups = [];
        $current = null;

        foreach ($this->items as $item) {
            $title = $item['group'] ?? null;
            if (null === $current || (null !== $title && $title !== $current['title'])) {
                if (null !== $current) {
                    $groups[] = $current;
                }

                $current = ['title' => $title, 'items' => []];
            }

            $current['items'][] = $item;
        }

        if (null !== $current) {
            $groups[] = $current;
        }

        return $groups;
    }
}
