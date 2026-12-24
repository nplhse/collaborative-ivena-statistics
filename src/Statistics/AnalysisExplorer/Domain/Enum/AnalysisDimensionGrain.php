<?php

declare(strict_types=1);

namespace App\Statistics\AnalysisExplorer\Domain\Enum;

/**
 * Unit of a time axis (#2997). A chronological unit is one period with its year. `month`, `quarter` and `week` are
 * seasonal: the same period of all years in one bucket. Stored analyses use these values, so their meaning stays.
 */
enum AnalysisDimensionGrain: string
{
    case Total = 'total';
    case Day = 'day';
    case CalendarWeek = 'calendar_week';
    case CalendarMonth = 'calendar_month';
    case CalendarQuarter = 'calendar_quarter';
    case Year = 'year';
    case Month = 'month';
    case Quarter = 'quarter';
    case Week = 'week';

    public function isTemporal(): bool
    {
        return self::Total !== $this;
    }

    public function isChronological(): bool
    {
        return match ($this) {
            self::Day, self::CalendarWeek, self::CalendarMonth, self::CalendarQuarter, self::Year => true,
            self::Month, self::Quarter, self::Week, self::Total => false,
        };
    }

    public function isSeasonal(): bool
    {
        return $this->isTemporal() && !$this->isChronological();
    }

    /**
     * The chronological unit whose periods a seasonal unit adds up.
     */
    public function chronological(): self
    {
        return match ($this) {
            self::Month => self::CalendarMonth,
            self::Quarter => self::CalendarQuarter,
            self::Week => self::CalendarWeek,
            default => $this,
        };
    }

    public function registryTemporalKey(): string
    {
        return self::Total === $this
            ? throw new \LogicException('Total is not a temporal registry key.') : $this->value;
    }

    public function labelTranslationKey(): string
    {
        return self::Total === $this
            ? 'stats.analysis_explorer.grain.total'
            : 'stats.analysis_explorer.dimension.'.$this->value;
    }
}
