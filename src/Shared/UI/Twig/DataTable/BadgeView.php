<?php

declare(strict_types=1);

namespace App\Shared\UI\Twig\DataTable;

use Symfony\Contracts\Translation\TranslatableInterface;

final readonly class BadgeView
{
    public function __construct(
        public string|TranslatableInterface $label,
        public string $cssClass,
        public BadgePresentation $presentation = BadgePresentation::Badge,
        public ?string $statusColor = null,
        public ?string $icon = null,
        public bool $animatedDot = false,
    ) {
    }

    /**
     * Palette labels are translation keys; raw fallback values are printed as they are.
     */
    public function isTranslatable(): bool
    {
        return $this->label instanceof TranslatableInterface;
    }
}
