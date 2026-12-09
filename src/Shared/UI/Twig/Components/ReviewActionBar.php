<?php

declare(strict_types=1);

namespace App\Shared\UI\Twig\Components;

use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;

/**
 * Decision bar below a review page (#1402): "Cancel" back to the list on the left, the page's decisions on the
 * right (default block). Used by the indication review and the ED match review.
 */
#[AsTwigComponent(name: 'ReviewActionBar', template: '@Shared/components/ReviewActionBar.html.twig')]
final class ReviewActionBar
{
    /** @psalm-suppress PossiblyUnusedProperty Consumed by ReviewActionBar.html.twig. */
    public string $cancelUrl = '';

    /**
     * Label of the cancel link; null for "Cancel" (`action.cancel`, messages).
     *
     * @psalm-suppress PossiblyUnusedProperty Consumed by ReviewActionBar.html.twig.
     */
    public ?string $cancelLabel = null;
}
