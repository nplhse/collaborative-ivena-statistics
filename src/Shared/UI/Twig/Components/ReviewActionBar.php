<?php

declare(strict_types=1);

namespace App\Shared\UI\Twig\Components;

use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;

/**
 * Decision bar below a review page (#1402): "Skip" (or the tool's "Leave open") on the left, the page's decisions
 * on the right (default block), optional notes on them below (`help` block). Used by the indication review, the ED
 * match review and the ED match validation.
 */
#[AsTwigComponent(name: 'ReviewActionBar', template: '@Shared/components/ReviewActionBar.html.twig')]
final class ReviewActionBar
{
    /**
     * The next open item; skipping saves nothing.
     *
     * @psalm-suppress PossiblyUnusedProperty Consumed by ReviewActionBar.html.twig.
     */
    public string $skipUrl = '';

    /**
     * The tool's wording, for example "Skip" or "Leave open".
     *
     * @psalm-suppress PossiblyUnusedProperty Consumed by ReviewActionBar.html.twig.
     */
    public string $skipLabel = '';

    /**
     * `data-test` of the skip link, for the tool's tests.
     *
     * @psalm-suppress PossiblyUnusedProperty Consumed by ReviewActionBar.html.twig.
     */
    public ?string $skipTestId = null;
}
