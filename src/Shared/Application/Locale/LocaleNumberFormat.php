<?php

declare(strict_types=1);

namespace App\Shared\Application\Locale;

/**
 * Numbers in pre-built texts (insights, e-mails) in the reader's locale: DE "15,9", EN "15.9" (#1242, #1608).
 *
 * The value is rounded half up first, as number_format() did, so only the separators change, never the digits.
 */
final class LocaleNumberFormat
{
    public static function decimal(float $value, int $fractionDigits, string $locale, bool $signed = false): string
    {
        $formatter = new \NumberFormatter($locale, \NumberFormatter::DECIMAL);
        $formatter->setAttribute(\NumberFormatter::MIN_FRACTION_DIGITS, $fractionDigits);
        $formatter->setAttribute(\NumberFormatter::MAX_FRACTION_DIGITS, $fractionDigits);
        $formatter->setAttribute(\NumberFormatter::ROUNDING_MODE, \NumberFormatter::ROUND_HALFUP);

        $rounded = round($value, $fractionDigits);
        if (0.0 === $rounded) {
            $rounded = 0.0; // no "-0,0"
        }

        $formatted = (string) $formatter->format($rounded);

        return $signed && $rounded >= 0.0 ? '+'.$formatted : $formatted;
    }

    /** Share in percent, for example "15,9%" (no space, as on the statistics pages). */
    public static function percent(float $value, int $fractionDigits, string $locale, bool $signed = false): string
    {
        return self::decimal($value, $fractionDigits, $locale, $signed).'%';
    }
}
