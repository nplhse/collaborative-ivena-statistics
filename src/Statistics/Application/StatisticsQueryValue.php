<?php

declare(strict_types=1);

namespace App\Statistics\Application;

use Symfony\Component\HttpFoundation\InputBag;

/**
 * Reads statistics query values without failing on invalid input (#1796).
 *
 * An invalid value is treated like a missing one, so the page falls back to its default silently. Symfony's
 * `InputBag::getInt()` and `getBoolean()` would answer "400 Bad Request" instead.
 */
final class StatisticsQueryValue
{
    /**
     * @template T of string|int|float|bool|null
     *
     * @param InputBag<T> $query
     */
    public static function int(InputBag $query, string $key): ?int
    {
        $value = $query->all()[$key] ?? null;
        if (\is_int($value)) {
            return $value;
        }

        return \is_string($value) && 1 === preg_match('/^-?\d{1,9}$/', trim($value)) ? (int) trim($value) : null;
    }

    /**
     * @template T of string|int|float|bool|null
     *
     * @param InputBag<T> $query
     */
    public static function bool(InputBag $query, string $key): bool
    {
        $value = $query->all()[$key] ?? null;
        if (!\is_scalar($value)) {
            return false;
        }

        return filter_var($value, \FILTER_VALIDATE_BOOLEAN, \FILTER_NULL_ON_FAILURE) ?? false;
    }

    /**
     * A drawer flag with three states (#2822): `1`/`true` is yes, `0`/`false` is no, anything else is no filter.
     */
    public static function optionalFlag(string $value): ?bool
    {
        return match (strtolower(trim($value))) {
            '1', 'true' => true,
            '0', 'false' => false,
            default => null,
        };
    }
}
