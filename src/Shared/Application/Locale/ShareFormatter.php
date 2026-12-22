<?php

declare(strict_types=1);

namespace App\Shared\Application\Locale;

use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A share as shown to the reader, with the rounding limits of the design guidelines (#2998): a positive share is never
 * shown as 0.0 %, a share below 100 never as 100.0 %. Only the text changes; calculations keep the exact value.
 */
final readonly class ShareFormatter
{
    private const float LOWER_LIMIT = 0.05;

    private const float UPPER_LIMIT = 99.95;

    public function __construct(
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * @param float $percent          the share in percent, 0 to 100
     * @param bool  $short            "< 0,1 %" instead of "unter 0,1 %", for table cells, chart axes and tooltips
     * @param bool  $dropZeroFraction "25 %" instead of "25,0 %", for KPI cards; tables keep the decimal so the column lines up
     */
    public function format(float $percent, string $locale, bool $short = false, bool $dropZeroFraction = false): string
    {
        if ($percent > 0.0 && $percent < self::LOWER_LIMIT) {
            return $this->limit('<', 'number.share.below', 0.1, $locale, $short);
        }

        if ($percent >= self::UPPER_LIMIT && $percent < 100.0) {
            return $this->limit('>', 'number.share.above', 99.9, $locale, $short);
        }

        return LocaleNumberFormat::share($percent, $locale, $dropZeroFraction);
    }

    private function limit(string $sign, string $key, float $limit, string $locale, bool $short): string
    {
        $share = LocaleNumberFormat::share($limit, $locale);

        return $short
            ? $sign."\u{00A0}".$share
            : $this->translator->trans($key, ['share' => $share], 'shared', $locale);
    }
}
