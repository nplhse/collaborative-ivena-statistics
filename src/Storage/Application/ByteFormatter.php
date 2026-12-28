<?php

declare(strict_types=1);

namespace App\Storage\Application;

/**
 * Human-readable sizes with binary steps (1 KB = 1024 B), as on the Admin dashboard. With a locale the decimal
 * separator follows it (#2734); without one, as in console output, it is a point.
 */
final class ByteFormatter
{
    public static function format(int $bytes, ?string $locale = null): string
    {
        if (abs($bytes) < 1024) {
            return $bytes.' B';
        }

        $value = (float) $bytes / 1024.0;
        $unit = 'KB';
        foreach (['MB', 'GB', 'TB'] as $larger) {
            if (abs($value) < 1024.0) {
                break;
            }

            $value /= 1024.0;
            $unit = $larger;
        }

        $decimals = \in_array($unit, ['GB', 'TB'], true) ? 2 : 1;
        if (null === $locale) {
            return sprintf('%.'.$decimals.'f %s', $value, $unit);
        }

        $formatter = new \NumberFormatter($locale, \NumberFormatter::DECIMAL);
        $formatter->setAttribute(\NumberFormatter::FRACTION_DIGITS, $decimals);
        // Only the separator follows the locale; the digits stay as in the console output.
        $formatter->setAttribute(\NumberFormatter::GROUPING_USED, 0);

        return $formatter->format($value).' '.$unit;
    }
}
