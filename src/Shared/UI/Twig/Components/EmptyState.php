<?php

declare(strict_types=1);

namespace App\Shared\UI\Twig\Components;

use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;

#[AsTwigComponent(name: 'EmptyState', template: '@Shared/components/EmptyState.html.twig')]
final class EmptyState
{
    public ?string $title = null;

    public ?string $description = null;

    public string $icon = 'tabler:mood-sad';
}
