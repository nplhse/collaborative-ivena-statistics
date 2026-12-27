<?php

declare(strict_types=1);

namespace App\Statistics\ClosureAnalytics\Application;

final class ClosureDurationFormatter
{
    public static function minutesFromSeconds(int|float $seconds): int
    {
        return (int) round(max(0.0, (float) $seconds) / 60.0);
    }

    /**
     * Text for the CSV export, the same in every language. Pages use ClosureDurationLabel.
     */
    public static function humanize(int|float $minutes): string
    {
        $units = ['week' => 'w', 'day' => 'd', 'hour' => 'h', 'minute' => 'min'];
        $texts = [];
        foreach (self::parts($minutes) as $unit => $value) {
            $texts[] = $value.' '.$units[$unit];
        }

        return implode(' ', $texts);
    }

    /**
     * Parts that are zero are left out. From one day on, the minutes are left out as well.
     *
     * @return array<'week'|'day'|'hour'|'minute', int>
     */
    public static function parts(int|float $minutes): array
    {
        $minutes = max(0, (int) round($minutes));
        $parts = [
            'week' => intdiv($minutes, 10_080),
            'day' => intdiv($minutes % 10_080, 1_440),
            'hour' => intdiv($minutes % 1_440, 60),
            'minute' => $minutes < 1_440 ? $minutes % 60 : 0,
        ];
        $parts = array_filter($parts, static fn (int $value): bool => $value > 0);

        return [] === $parts ? ['minute' => 0] : $parts;
    }
}
