<?php

declare(strict_types=1);

namespace App\Analytics\Infrastructure\Query;

use App\Analytics\Domain\AnalyticsCalendar;
use Doctrine\DBAL\Connection;

/**
 * Distinct users per Berlin calendar month (#2695).
 */
final readonly class AnalyticsMonthlyUsersQuery
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    /**
     * Ended months before `$currentMonth` without a stored count whose raw rows are complete: the first day of the
     * month is aggregated and no day of the month has its raw rows deleted.
     *
     * @return list<\DateTimeImmutable> first days of the months, oldest first
     */
    public function countableEndedMonths(\DateTimeImmutable $currentMonth): array
    {
        $rows = $this->connection->fetchFirstColumn(
            <<<'SQL'
                SELECT r.date
                FROM analytics_aggregation_run r
                WHERE r.date < :currentMonth
                  AND EXTRACT(DAY FROM r.date) = 1
                  AND NOT EXISTS (SELECT 1 FROM analytics_active_users_monthly m WHERE m.month = r.date)
                  AND NOT EXISTS (
                      SELECT 1 FROM analytics_aggregation_run p
                      WHERE p.date >= r.date AND p.date < r.date + INTERVAL '1 month' AND p.raw_purged_at IS NOT NULL
                  )
                ORDER BY r.date
                SQL,
            ['currentMonth' => $currentMonth->format('Y-m-d')],
        );

        return array_map(
            static fn (mixed $date): \DateTimeImmutable => new \DateTimeImmutable((string) $date, AnalyticsCalendar::timezone()),
            $rows,
        );
    }

    /**
     * Distinct users with raw rows from `$from` up to `$toExclusive` (Berlin times).
     */
    public function distinctUsersBetween(\DateTimeImmutable $from, \DateTimeImmutable $toExclusive): int
    {
        $count = $this->connection->fetchOne(
            'SELECT COUNT(DISTINCT analytics_user_key) FROM analytics_request WHERE occurred_at >= :from AND occurred_at < :to AND analytics_user_key IS NOT NULL',
            [
                'from' => $from->setTimezone(AnalyticsCalendar::timezone())->format('Y-m-d H:i:s'),
                'to' => $toExclusive->setTimezone(AnalyticsCalendar::timezone())->format('Y-m-d H:i:s'),
            ],
        );

        return is_numeric($count) ? (int) $count : 0;
    }

    /**
     * Stored counts of the months from `$from` up to `$toExclusive`, keyed by the first day of the month (`Y-m-d`).
     *
     * @return array<string, int>
     */
    public function storedMonths(\DateTimeImmutable $from, \DateTimeImmutable $toExclusive): array
    {
        $rows = $this->connection->fetchAllKeyValue(
            'SELECT month, users FROM analytics_active_users_monthly WHERE month >= :from AND month < :to ORDER BY month',
            ['from' => $from->format('Y-m-d'), 'to' => $toExclusive->format('Y-m-d')],
        );

        $result = [];
        foreach ($rows as $month => $users) {
            $result[(string) $month] = is_numeric($users) ? (int) $users : 0;
        }

        return $result;
    }
}
