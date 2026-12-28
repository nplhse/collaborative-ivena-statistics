<?php

declare(strict_types=1);

namespace App\Statistics\Application\CellSuppression;

/**
 * Decides whether a chart shows nothing because its values are hidden (#2996). Zeros next to hidden values draw
 * nothing either, so they do not count as shown. A chart without hidden values is always drawn, also with zeros only.
 *
 * It reads only what the page may show: the values with null for hidden ones, and the texts of the hidden ones.
 */
final class HiddenChartValues
{
    /**
     * @param array<mixed> $values           numbers or null, nested for a heatmap or several series
     * @param array<mixed> $suppressedLabels text of each hidden value, null for the others, nested alike
     */
    public static function areAll(array $values, array $suppressedLabels): bool
    {
        $hidden = false;
        array_walk_recursive($suppressedLabels, static function (mixed $label) use (&$hidden): void {
            $hidden = $hidden || null !== $label;
        });

        $shown = false;
        array_walk_recursive($values, static function (mixed $value) use (&$shown): void {
            $shown = $shown || $value > 0;
        });

        return $hidden && !$shown;
    }
}
