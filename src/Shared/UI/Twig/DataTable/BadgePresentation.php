<?php

declare(strict_types=1);

namespace App\Shared\UI\Twig\DataTable;

enum BadgePresentation: string
{
    case Badge = 'badge';
    case Status = 'status';
    /** Neutral text with a level indicator or an icon, without a badge. */
    case Property = 'property';
}
