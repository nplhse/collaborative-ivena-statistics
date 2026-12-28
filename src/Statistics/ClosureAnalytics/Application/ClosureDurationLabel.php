<?php

declare(strict_types=1);

namespace App\Statistics\ClosureAnalytics\Application;

use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A closure duration with the units of the page language, for example "1 Wo. 5 Tg. 14 Std." (#3300).
 */
final readonly class ClosureDurationLabel
{
    public function __construct(private TranslatorInterface $translator)
    {
    }

    public function format(int|float $minutes): string
    {
        $texts = [];
        foreach (ClosureDurationFormatter::parts($minutes) as $unit => $value) {
            $texts[] = $value."\u{a0}".$this->unit($unit);
        }

        return implode(' ', $texts);
    }

    /**
     * @param 'week'|'day'|'hour'|'minute' $unit
     */
    public function unit(string $unit): string
    {
        return $this->translator->trans('stats.closure.duration.unit.'.$unit, domain: 'statistics');
    }
}
