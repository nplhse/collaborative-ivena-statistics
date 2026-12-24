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

    /**
     * Share in percent with one decimal and the percent sign of the locale: DE "55,6 %" (non-breaking space), EN "55.6%".
     * Without the rounding limits of the design guidelines; ShareFormatter adds them (#2998).
     * With $dropZeroFraction a whole share has no decimal: "25 %" instead of "25,0 %".
     */
    public static function share(float $percent, string $locale, bool $dropZeroFraction = false): string
    {
        $formatter = new \NumberFormatter($locale, \NumberFormatter::PERCENT);
        $formatter->setAttribute(\NumberFormatter::MIN_FRACTION_DIGITS, $dropZeroFraction ? 0 : 1);
        $formatter->setAttribute(\NumberFormatter::MAX_FRACTION_DIGITS, 1);

        return (string) $formatter->format(round($percent, 1) / 100.0);
    }

    /** Count without decimals and with the thousands separator of the locale: DE "1.240", EN "1,240". */
    public static function count(int|float $value, string $locale): string
    {
        return self::decimal((float) $value, 0, $locale);
    }

    /** Factor with one decimal: DE "1,8×", EN "1.8×". */
    public static function factor(float $value, string $locale): string
    {
        return self::decimal($value, 1, $locale).'×';
    }

    /**
     * Relative change in percent with the percent sign of the locale: DE "+15,9 %" (non-breaking space), EN "+15.9%".
     * A share uses ShareFormatter, which knows the rounding limits.
     */
    public static function percent(float $value, int $fractionDigits, string $locale, bool $signed = false): string
    {
        $formatter = new \NumberFormatter($locale, \NumberFormatter::PERCENT);
        $formatter->setAttribute(\NumberFormatter::MIN_FRACTION_DIGITS, $fractionDigits);
        $formatter->setAttribute(\NumberFormatter::MAX_FRACTION_DIGITS, $fractionDigits);

        $rounded = round($value, $fractionDigits);
        if (0.0 === $rounded) {
            $rounded = 0.0; // no "-0,0 %"
        }

        $formatted = (string) $formatter->format($rounded / 100.0);

        return $signed && $rounded >= 0.0 ? '+'.$formatted : $formatted;
    }
}
