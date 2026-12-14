<?php

declare(strict_types=1);

namespace App\Shared\UI\Twig\Components;

use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;

/**
 * A block of a page that loads in its own request after the page has rendered (#1012): a lazy Turbo Frame with a
 * loading placeholder (the `content` slot) and an error state. A slow or failing block delays or breaks only itself.
 * The frame response must render a `<turbo-frame>` with the same id. See docs/03-development/twig-components.md#lazyframe.
 */
#[AsTwigComponent(name: 'LazyFrame', template: '@Shared/components/LazyFrame.html.twig')]
final class LazyFrame
{
    /** The frame id; the response of `src` must contain a `<turbo-frame>` with this id. */
    public string $id;

    /** The URL of the frame; it carries the query of the page, so the same filter and permission checks apply. */
    public string $src;

    /**
     * Where links inside the frame navigate: `_top` (the whole page, the default, so sorting and filter links keep
     * the page URL) or `null` for navigation inside the frame.
     *
     * @psalm-suppress PossiblyUnusedProperty Consumed by LazyFrame.html.twig.
     */
    public ?string $target = '_top';
}
