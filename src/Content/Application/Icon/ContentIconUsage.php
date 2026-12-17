<?php

declare(strict_types=1);

namespace App\Content\Application\Icon;

/**
 * One stored icon of page content and where it is used, for `app:content:check-icons` (#2569).
 */
final readonly class ContentIconUsage
{
    public function __construct(
        public string $location,
        public string $icon,
    ) {
    }
}
