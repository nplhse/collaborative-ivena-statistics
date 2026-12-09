<?php

declare(strict_types=1);

namespace App\Allocation\Application\FreeText;

/**
 * How the free-text evaluation breaks down its counts (#1571).
 */
enum FreeTextGrouping: string
{
    case TOTAL = 'total';
    case HOSPITAL = 'hospital';
    case MONTH = 'month';
}
