<?php

declare(strict_types=1);

namespace App\Statistics\Application\Mapping;

/**
 * Precise transport duration in minutes from projection timestamps (for KPI aggregates).
 *
 * A transport time is valid when both timestamps exist and arrival is not before creation (#1787). Negative durations
 * yield NULL, so AVG and PERCENTILE_CONT leave them out like missing values; the time buckets
 * ({@see StatisticsTransportTimeBucketSql}) read the projection column `transport_time_minutes`, which is NULL for
 * the same rows.
 */
final class StatisticsTransportTimeSql
{
    public const string PRECISE_MINUTES_EXPRESSION = 'CASE WHEN arrival_at >= created_at THEN EXTRACT(EPOCH FROM (arrival_at - created_at)) / 60.0 END';

    public static function preciseMinutesExpression(?string $tableAlias = null): string
    {
        if (null === $tableAlias || '' === $tableAlias) {
            return self::PRECISE_MINUTES_EXPRESSION;
        }

        return sprintf(
            'CASE WHEN %1$sarrival_at >= %1$screated_at THEN EXTRACT(EPOCH FROM (%1$sarrival_at - %1$screated_at)) / 60.0 END',
            $tableAlias.'.',
        );
    }

    /**
     * Row condition for a valid transport time, for queries that read single durations instead of aggregates.
     */
    public static function validCondition(?string $tableAlias = null): string
    {
        $prefix = null === $tableAlias || '' === $tableAlias ? '' : $tableAlias.'.';

        return sprintf('%1$sarrival_at >= %1$screated_at', $prefix);
    }

    public static function medianPreciseMinutes(?string $tableAlias = null): string
    {
        return sprintf(
            'PERCENTILE_CONT(0.5) WITHIN GROUP (ORDER BY %s)',
            self::preciseMinutesExpression($tableAlias),
        );
    }

    public static function meanPreciseMinutes(?string $tableAlias = null): string
    {
        return sprintf('AVG(%s)', self::preciseMinutesExpression($tableAlias));
    }

    public static function percentilePreciseMinutes(float $percentile, ?string $tableAlias = null): string
    {
        return sprintf(
            'PERCENTILE_CONT(%s) WITHIN GROUP (ORDER BY %s)',
            rtrim(rtrim(sprintf('%.4F', $percentile), '0'), '.'),
            self::preciseMinutesExpression($tableAlias),
        );
    }
}
