<?php

declare(strict_types=1);

namespace App\Shared\Domain;

/**
 * Ids are PostgreSQL `integer` columns. A larger number cannot belong to a record, and the query would fail (#3156).
 */
final class DatabaseId
{
    public const int MAX = 2_147_483_647;

    public static function exceedsRange(mixed $value): bool
    {
        return (\is_int($value) || (\is_string($value) && ctype_digit($value))) && (int) $value > self::MAX;
    }

    /**
     * The id from request input, or null when the value is not a number from 1 to MAX.
     */
    public static function fromInput(mixed $value): ?int
    {
        if (!\is_int($value) && (!\is_string($value) || !ctype_digit($value))) {
            return null;
        }

        $id = (int) $value;

        return $id > 0 && $id <= self::MAX ? $id : null;
    }
}
