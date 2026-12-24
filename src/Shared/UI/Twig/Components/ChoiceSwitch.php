<?php

declare(strict_types=1);

namespace App\Shared\UI\Twig\Components;

use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;

/**
 * Switch between a few choices of one setting (#3164): a button group from a breakpoint upward, below it a dropdown that
 * names the current choice. With fewer than {@see self::DROPDOWN_MIN_ITEMS} choices the group is shown at every width.
 */
#[AsTwigComponent(name: 'ChoiceSwitch', template: '@Shared/components/ChoiceSwitch.html.twig')]
final class ChoiceSwitch
{
    public const int DROPDOWN_MIN_ITEMS = 3;

    /**
     * Choices in display order. `label` is display text; a choice with `url` is a link, without it a button; `badge` is a
     * count after the label; `attr` adds attributes to the link or button (for example `data-action`).
     *
     * @var list<array{label: string, active?: bool, url?: string, badge?: int|string, testId?: string, attr?: array<string, int|string>}>
     */
    public array $items = [];

    /** Accessible name of the switch (also read before the current choice on the dropdown button). */
    public string $label = '';

    /** Bootstrap breakpoint from which the button group is shown instead of the dropdown. */
    public string $breakpoint = 'md';

    /** `sm` for small buttons. */
    public ?string $size = null;

    public bool $fullWidth = false;

    /** Classes of the group; `flex-wrap gap-2` shows separate buttons that may wrap. */
    public string $groupClass = 'btn-group';

    public string $activeClass = 'active';

    public ?string $inactiveClass = null;

    /** The page changes without a request, so the dropdown button has to follow the choice in the browser. */
    public bool $inPage = false;

    public ?string $testId = null;

    public function getCollapses(): bool
    {
        return \count($this->items) >= self::DROPDOWN_MIN_ITEMS;
    }

    public function getActiveLabel(): string
    {
        foreach ($this->items as $item) {
            if ($item['active'] ?? false) {
                return $item['label'];
            }
        }

        return $this->label;
    }
}
