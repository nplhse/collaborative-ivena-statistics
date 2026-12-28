<?php

declare(strict_types=1);

namespace App\Statistics\UI\Twig\Components;

use App\Shared\Application\Locale\LocaleNumberFormat;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;

#[AsTwigComponent(name: 'Statistics:DeltaIndicator', template: '@Statistics/components/DeltaIndicator.html.twig')]
final class DeltaIndicator
{
    public int|float|null $value = null;

    /**
     * `percent` for a relative change, `pp` for the difference between two shares
     * (percentage points), `count`, `decimal` or `minutes`.
     */
    public string $unit = 'percent';

    public string $display = 'badge';

    public string $ariaKey = '';

    public string $whenZero = 'hide';

    public string $title = '';

    public string $extraClass = '';

    /**
     * Same meaning as on KpiCard: without it every change is grey. With it an increase is green and a
     * decrease red; set it only where the direction can be read as good or bad.
     */
    public bool $colorizeTrend = false;

    /** Swaps green and red for figures where more is worse. Has no effect without colorizeTrend. */
    public bool $invertTrend = false;

    /** False leaves the unit of percentage points out in print, for narrow columns (#3189). The page has to name it. */
    public bool $unitInPrint = true;

    public function __construct(
        private readonly TranslatorInterface $translator,
    ) {
    }

    public function isVisible(): bool
    {
        if (null === $this->value) {
            return false;
        }

        return !$this->isZero() || 'neutral' === $this->whenZero;
    }

    public function getLabel(): string
    {
        return $this->format(
            'pp' === $this->unit ? $this->translator->trans('stats.unit.percentage_points.short', [], 'statistics') : null,
        );
    }

    /**
     * The number without its unit, or null when print shows the same label as the screen.
     */
    public function getPrintLabel(): ?string
    {
        return !$this->unitInPrint && 'pp' === $this->unit ? $this->format(null) : null;
    }

    /**
     * Explicit title wins; percentage-point deltas fall back to the spelled-out unit.
     */
    public function getTitleText(): string
    {
        if ('' !== $this->title || 'pp' !== $this->unit) {
            return $this->title;
        }

        return $this->translator->trans('stats.unit.percentage_points.long', [], 'statistics');
    }

    public function getCssClass(): string
    {
        $value = (float) ($this->value ?? 0);
        $text = 'text' === $this->display;
        if (!$this->colorizeTrend || 0.0 === $value) {
            $tone = $text ? 'text-secondary' : 'badge bg-secondary-lt stats-rank-shift-badge';
        } elseif (($value > 0) !== $this->invertTrend) {
            $tone = $text ? 'text-green' : 'badge bg-green-lt stats-rank-shift-badge';
        } else {
            $tone = $text ? 'text-red' : 'badge bg-red-lt stats-rank-shift-badge';
        }

        $extra = trim($this->extraClass);

        // "-1,7 %-Punkte" must not break at the hyphen of the unit (#1608). Without position-relative, the visually hidden
        // text of a column outside the visible part of a scrolling table makes the page wider (#3368).
        return ('' === $extra ? $tone : $tone.' '.$extra).' text-nowrap position-relative';
    }

    public function getScreenReaderText(): string
    {
        // Screen readers get the spelled-out unit; "pp" would be read letter by letter.
        $delta = 'pp' === $this->unit
            ? $this->format($this->translator->trans('stats.unit.percentage_points.spoken', [], 'statistics'))
            : $this->getLabel();

        return $this->translator->trans($this->ariaKey, ['delta' => $delta], 'statistics');
    }

    private function format(?string $percentagePointUnit): string
    {
        $value = (float) ($this->value ?? 0);
        $locale = $this->translator->getLocale();
        $magnitude = match ($this->unit) {
            'count' => LocaleNumberFormat::decimal($value, 0, $locale),
            'decimal' => LocaleNumberFormat::decimal($value, 1, $locale),
            'minutes' => LocaleNumberFormat::decimal($value, 1, $locale).' '.$this->translator->trans('stats.reports.monthly.kpi.minutes', [], 'statistics'),
            'pp' => LocaleNumberFormat::decimal($value, 1, $locale).(null === $percentagePointUnit ? '' : ' '.$percentagePointUnit),
            default => LocaleNumberFormat::percent($value, 1, $locale),
        };

        return $value > 0 ? '+'.$magnitude : $magnitude;
    }

    private function isZero(): bool
    {
        return 0.0 === (float) $this->value;
    }
}
