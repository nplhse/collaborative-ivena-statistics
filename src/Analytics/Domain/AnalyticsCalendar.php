<?php

declare(strict_types=1);

namespace App\Analytics\Domain;

use Symfony\Component\Clock\Clock;

final class AnalyticsCalendar
{
    public const string TIMEZONE = 'Europe/Berlin';

    public static function timezone(): \DateTimeZone
    {
        return new \DateTimeZone(self::TIMEZONE);
    }

    public static function startOfToday(): \DateTimeImmutable
    {
        return Clock::get()->now()->setTimezone(self::timezone())->modify('today');
    }

    public static function yesterday(): \DateTimeImmutable
    {
        return Clock::get()->now()->setTimezone(self::timezone())->modify('yesterday');
    }

    /**
     * Midnight of the Berlin calendar day of the given moment, whatever its time zone: 2026-11-30 23:30 UTC is
     * 2026-12-01 00:30 in Berlin and belongs to 2026-12-01.
     */
    public static function startOfDay(\DateTimeImmutable $date): \DateTimeImmutable
    {
        return new \DateTimeImmutable($date->setTimezone(self::timezone())->format('Y-m-d'), self::timezone());
    }

    public static function daysAgo(int $days): \DateTimeImmutable
    {
        return self::startOfToday()->modify(sprintf('-%d days', $days));
    }

    /**
     * Inclusive start and exclusive end of the Berlin calendar day.
     *
     * @return array{0: \DateTimeImmutable, 1: \DateTimeImmutable}
     */
    public static function dayBounds(\DateTimeImmutable $date): array
    {
        $from = self::startOfDay($date);
        $to = $from->modify('+1 day');

        return [$from, $to];
    }
}
