<?php

declare(strict_types=1);

namespace App\Statistics\ClosedDepartmentAssignments\Application;

/**
 * Share and delta helpers that never invent percentages for empty denominators.
 */
final class ClosedDepartmentShareMath
{
    public static function percent(int $numerator, int $denominator): ?float
    {
        if ($denominator <= 0) {
            return null;
        }

        // #2998: unrounded, so the formatter can show its rounding limits; deltaPp() rounds it.
        return (float) (100 * $numerator / $denominator);
    }

    public static function deltaPp(?float $closedPercent, ?float $regularPercent): ?float
    {
        if (null === $closedPercent || null === $regularPercent) {
            return null;
        }

        // #2998: the difference is taken between the shares as they are shown.
        return round(round($closedPercent, 1) - round($regularPercent, 1), 1);
    }

    public static function deltaMinutes(?float $closedMinutes, ?float $regularMinutes): ?float
    {
        if (null === $closedMinutes || null === $regularMinutes) {
            return null;
        }

        return round($closedMinutes - $regularMinutes, 1);
    }
}
