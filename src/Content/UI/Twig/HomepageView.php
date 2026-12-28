<?php

declare(strict_types=1);

namespace App\Content\UI\Twig;

/** The rendered content of the homepage (#433) with its title and description. */
final readonly class HomepageView
{
    public function __construct(
        public string $title,
        public ?string $summary,
        public string $html,
    ) {
    }
}
