<?php

declare(strict_types=1);

namespace App\Analytics\Application\Service;

use App\Analytics\Application\DTO\AnalyticsRetentionResult;
use App\Analytics\Domain\AnalyticsCalendar;
use Doctrine\DBAL\Connection;
use Symfony\Component\Clock\Clock;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class AnalyticsRawRetentionService
{
    /**
     * Days a month whose users are not counted yet may hold its raw rows beyond the retention period (#2695), for a
     * scheduled aggregation that failed. After that the rows are deleted and the month stays without a count.
     */
    public const int MONTHLY_COUNT_GRACE_DAYS = 7;

    /** @psalm-suppress PossiblyUnusedMethod */
    public function __construct(
        private Connection $connection,
        #[Autowire(param: 'app.analytics.raw_retention_days')]
        private int $retentionDays,
    ) {
    }

    public function retentionDays(): int
    {
        return max(1, $this->retentionDays);
    }

    public function purgeExpiredRaw(bool $dryRun = false): AnalyticsRetentionResult
    {
        $cutoff = AnalyticsCalendar::daysAgo($this->retentionDays());
        $eligibleDates = $this->eligibleDates($cutoff, AnalyticsCalendar::daysAgo($this->retentionDays() + self::MONTHLY_COUNT_GRACE_DAYS));

        if ([] === $eligibleDates) {
            return new AnalyticsRetentionResult(0, []);
        }

        $dateStrings = array_map(
            static fn (\DateTimeImmutable $date): string => $date->format('Y-m-d'),
            $eligibleDates,
        );

        if ($dryRun) {
            return new AnalyticsRetentionResult(
                requestsDeleted: $this->countRawForDates('analytics_request', $eligibleDates),
                datesCleaned: $dateStrings,
            );
        }

        $requestsDeleted = 0;
        foreach ($eligibleDates as $date) {
            [$from, $to] = AnalyticsCalendar::dayBounds($date);
            $requestsDeleted += $this->deleteRawBetween('analytics_request', $from, $to);
            $this->connection->executeStatement(
                'UPDATE analytics_aggregation_run SET raw_purged_at = COALESCE(raw_purged_at, :now) WHERE date = :date',
                ['now' => Clock::get()->now()->setTimezone(AnalyticsCalendar::timezone())->format('Y-m-d H:i:s'), 'date' => $date->format('Y-m-d')],
            );
        }

        return new AnalyticsRetentionResult(
            requestsDeleted: $requestsDeleted,
            datesCleaned: $dateStrings,
        );
    }

    /**
     * Aggregated days before the cutoff. A day of a month whose users can still be counted (#2695) is held until
     * `$holdCutoff`: the month has no stored count, its first day is aggregated and none of its days is purged.
     *
     * @return list<\DateTimeImmutable>
     */
    private function eligibleDates(\DateTimeImmutable $cutoff, \DateTimeImmutable $holdCutoff): array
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

    /**
     * @param list<\DateTimeImmutable> $dates
     */
    private function countRawForDates(string $table, array $dates): int
    {
        $total = 0;
        foreach ($dates as $date) {
            [$from, $to] = AnalyticsCalendar::dayBounds($date);
            $total += $this->toInt($this->connection->fetchOne(
                sprintf(
                    'SELECT COUNT(*) FROM %s WHERE occurred_at >= :from AND occurred_at < :to',
                    $table,
                ),
                [
                    'from' => $from->format('Y-m-d H:i:s'),
                    'to' => $to->format('Y-m-d H:i:s'),
                ],
            ));
        }

        return $total;
    }

    private function deleteRawBetween(string $table, \DateTimeImmutable $from, \DateTimeImmutable $to): int
    {
        return (int) $this->connection->executeStatement(
            sprintf(
                'DELETE FROM %s WHERE occurred_at >= :from AND occurred_at < :to',
                $table,
            ),
            [
                'from' => $from->format('Y-m-d H:i:s'),
                'to' => $to->format('Y-m-d H:i:s'),
            ],
        );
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
