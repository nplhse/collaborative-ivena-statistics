<?php

declare(strict_types=1);

namespace App\Shared\UI\Twig\Components;

use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;

#[AsTwigComponent(name: 'ChoiceSwitch', template: '@Shared/components/ChoiceSwitch.html.twig')]
final class ChoiceSwitch
{
    private const int DROPDOWN_FROM = 3;

    /**
     * Translated name of the switch, for assistive technology.
     *
     * @psalm-suppress PropertyNotSetInConstructor Hydrated by Twig Component attributes.
     */
    public string $label;

    /**
     * A choice with `href` is a link, every other choice a button. `attributes` go to the button and to the menu entry,
     * `testId` only to the button.
     *
     * @var list<array{label: string, active: bool, href?: string, icon?: string, badge?: int|string, testId?: string, attributes?: array<string, string|int>}>
     */
    public array $choices = [];

    /** Bootstrap breakpoint from which the button group is shown instead of the dropdown. */
    public string $breakpoint = 'md';

    public bool $small = true;

    public bool $fullWidth = false;

    /** Shows only the icons in the button group; the menu always shows the names. */
    public bool $iconOnly = false;

    /** The page changes the choice without a new response, so the browser updates the name on the menu button. */
    public bool $clientSide = false;

    public string $groupClass = 'btn-group';

    public string $buttonClass = '';

    public string $activeClass = 'active';

    public string $inactiveClass = '';

    /** The admin area needs `btn-secondary`; the default is the neutral Tabler button. */
    public string $menuButtonClass = '';

    public ?string $testId = null;

    public function hasDropdown(): bool
    {
        return \count($this->choices) >= self::DROPDOWN_FROM;
    }

    /**
     * @return array{label: string, active: bool, href?: string, icon?: string, badge?: int|string, testId?: string, attributes?: array<string, string|int>}|null
     */
    public function getCurrentChoice(): ?array
    {
        return array_find($this->choices, static fn (array $choice): bool => $choice['active']);
    }
}
