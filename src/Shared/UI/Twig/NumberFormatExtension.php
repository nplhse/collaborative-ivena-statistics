<?php

declare(strict_types=1);

namespace App\Shared\UI\Twig;

use App\Shared\Application\Locale\LocaleNumberFormat;
use App\Shared\Application\Locale\ShareFormatter;
use Symfony\Component\Translation\LocaleSwitcher;
use Twig\Attribute\AsTwigFilter;

/**
 * Shares, counts and factors in the language of the page, by the rules of the design guidelines (#2998).
 * `assets/lib/format-number.js` follows the same rules in charts.
 */
final readonly class NumberFormatExtension
{
    public function __construct(
        private ShareFormatter $shareFormatter,
        private LocaleSwitcher $localeSwitcher,
    ) {
    }

    #[AsTwigFilter('format_share')]
    public function share(int|float $percent, bool $short = false, bool $dropZeroFraction = false): string
    {
        return $this->shareFormatter->format((float) $percent, $this->localeSwitcher->getLocale(), $short, $dropZeroFraction);
    }

    #[AsTwigFilter('format_count')]
    public function count(int|float $value): string
    {
        return LocaleNumberFormat::count($value, $this->localeSwitcher->getLocale());
    }

    #[AsTwigFilter('format_factor')]
    public function factor(int|float $value): string
    {
        return LocaleNumberFormat::factor((float) $value, $this->localeSwitcher->getLocale());
    }
}
