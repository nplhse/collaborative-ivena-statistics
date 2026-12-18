<?php

declare(strict_types=1);

namespace App\Analytics\Infrastructure\Query;

use App\Analytics\Domain\AnalyticsCalendar;
use Doctrine\DBAL\Connection;

/**
 * Reads which raw analytics rows may be deleted and how many there are (#2748, ADR 009).
 */
final readonly class AnalyticsRetentionQuery
{
    /** @psalm-suppress PossiblyUnusedMethod Symfony autowires this service */
    public function __construct(
        private Connection $connection,
    ) {
    }

    /**
     * Aggregated days before the cutoff. A day of a month whose users can still be counted (#2695) is held until
     * `$holdCutoff`: the month has no stored count, its first day is aggregated and none of its days is purged.
     *
     * @return list<\DateTimeImmutable>
     */
    public function eligibleDates(\DateTimeImmutable $cutoff, \DateTimeImmutable $holdCutoff): array
    {
        $rows = $this->connection->fetchFirstColumn(
            <<<'SQL'
                SELECT r.date
                FROM analytics_aggregation_run r
                WHERE r.date < :cutoff
                  AND NOT (
                      r.date >= :holdCutoff
                      AND EXISTS (
                          SELECT 1 FROM analytics_aggregation_run f
                          WHERE f.date = CAST(date_trunc('month', r.date) AS date)
                            AND NOT EXISTS (SELECT 1 FROM analytics_active_users_monthly m WHERE m.month = f.date)
                            AND NOT EXISTS (
                                SELECT 1 FROM analytics_aggregation_run p
                                WHERE p.date >= f.date AND p.date < f.date + INTERVAL '1 month' AND p.raw_purged_at IS NOT NULL
                            )
                      )
                  )
                ORDER BY r.date ASC
                SQL,
            ['cutoff' => $cutoff->format('Y-m-d'), 'holdCutoff' => $holdCutoff->format('Y-m-d')],
        );

        $dates = [];
        foreach ($rows as $value) {
            $dates[] = AnalyticsCalendar::startOfDay(
                new \DateTimeImmutable((string) $value, AnalyticsCalendar::timezone()),
            );
        }

        return $dates;
    }

    public function countRequestsBetween(\DateTimeImmutable $from, \DateTimeImmutable $to): int
    {
        return $this->toInt($this->connection->fetchOne(
            'SELECT COUNT(*) FROM analytics_request WHERE occurred_at >= :from AND occurred_at < :to',
            [
                'from' => $from->format('Y-m-d H:i:s'),
                'to' => $to->format('Y-m-d H:i:s'),
            ],
        ));
    }

    /**
     * pdo_pgsql returns the counts read here as int. Any other value (a numeric string from another driver, null or
     * false) is read as a number where possible and as 0 otherwise, so a page never fails on a driver type (#1934).
     */
    private function toInt(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }
}
