<?php

declare(strict_types=1);

namespace App\Statistics\GenericAnalysis\Domain;

/**
 * The projection that generic allocation analyses read, and the alias under which every query reads it. Dimension
 * and metric expressions are qualified with this alias when they are defined, so that a query can join further
 * tables without ambiguous column names (#2845).
 */
final class AllocationProjection
{
    public const string TABLE = 'allocation_stats_projection';

    public const string ALIAS = 'a';

    public static function column(string $column): string
    {
        return self::ALIAS.'.'.$column;
    }
}
