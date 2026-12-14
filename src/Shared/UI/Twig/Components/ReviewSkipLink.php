<?php

declare(strict_types=1);

namespace App\Shared\UI\Twig\Components;

use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;

/**
 * "Skip" / "Leave open" on the left of the decision bar of a review page (#1402, rendered by ReviewActionBar): goes
 * to the next open item without saving anything. The label is the tool's own wording.
 */
#[AsTwigComponent(name: 'ReviewSkipLink', template: '@Shared/components/ReviewSkipLink.html.twig')]
final class ReviewSkipLink
{
    /** @psalm-suppress PossiblyUnusedProperty Consumed by ReviewSkipLink.html.twig. */
    public string $href = '';

    /** @psalm-suppress PossiblyUnusedProperty Consumed by ReviewSkipLink.html.twig. */
    public string $label = '';
}
