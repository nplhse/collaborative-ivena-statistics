<?php

declare(strict_types=1);

namespace App\Kpi\Application\Service;

use App\Shared\Application\DateTime\CalendarBucket;

/**
 * Period switch of the admin dashboard (#2656): the last 30, 90 or 365 Berlin calendar days including today, or all
 * data. The first case is the default.
 */
enum KpiPeriod: string
{
    case Days30 = '30';
    case Days90 = '90';
    case Days365 = '365';
    case All = 'all';

    /**
     * Anything that is not one of the cases falls back to the default.
     */
    public static function fromQuery(string $value): self
    {
        return self::tryFrom($value) ?? self::Days30;
    }

    /**
     * Length in days; null for all data, whose length depends on the first day with data.
     */
    public function days(): ?int
    {
        return self::All === $this ? null : (int) $this->value;
    }

    /**
     * Grouping of the dashboard charts: days for 30 days, calendar weeks for 90, calendar months for longer periods.
     */
    public function bucket(): CalendarBucket
    {
        return match ($this) {
            self::Days30 => CalendarBucket::Day,
            self::Days90 => CalendarBucket::Week,
            self::Days365, self::All => CalendarBucket::Month,
        };
    }
}
