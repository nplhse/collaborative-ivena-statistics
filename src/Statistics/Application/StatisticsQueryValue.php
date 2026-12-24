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
        return self::parseInt($query->all()[$key] ?? null);
    }

    /**
     * An id or another number above zero.
     *
     * @template T of string|int|float|bool|null
     *
     * @param InputBag<T> $query
     */
    public static function positiveInt(InputBag $query, string $key): ?int
    {
        return self::parsePositiveInt($query->all()[$key] ?? null);
    }

    /**
     * The same rule for a value that is already read from the query. Ten or more digits are invalid, because they can
     * exceed the integer range of PostgreSQL and the query would fail (#2699).
     */
    public static function parsePositiveInt(mixed $value): ?int
    {
        $int = self::parseInt($value);

        return null !== $int && $int > 0 ? $int : null;
    }

    /**
     * A text that PostgreSQL can store: valid UTF-8 without a NUL byte. Anything else counts as empty (#2699).
     *
     * @template T of string|int|float|bool|null
     *
     * @param InputBag<T> $query
     */
    public static function text(InputBag $query, string $key): string
    {
        return self::parseText($query->all()[$key] ?? null);
    }

    public static function parseText(mixed $value): string
    {
        return \is_string($value) && mb_check_encoding($value, 'UTF-8') && !str_contains($value, "\0") ? trim($value) : '';
    }

    /**
     * One of the allowed values, otherwise the default.
     *
     * @template T of string|int|float|bool|null
     * @template V of string
     *
     * @param InputBag<T> $query
     * @param list<V>     $allowed
     * @param V           $default
     *
     * @return V
     */
    public static function oneOf(InputBag $query, string $key, array $allowed, string $default): string
    {
        $index = array_search(self::text($query, $key), $allowed, true);

        return false === $index ? $default : $allowed[$index];
    }

    /**
     * One of the allowed numbers, for example a page size, otherwise the default.
     *
     * @template T of string|int|float|bool|null
     * @template V of int
     *
     * @param InputBag<T> $query
     * @param list<V>     $allowed
     * @param V           $default
     *
     * @return V
     */
    public static function intOneOf(InputBag $query, string $key, array $allowed, int $default): int
    {
        $index = array_search(self::int($query, $key), $allowed, true);

        return false === $index ? $default : $allowed[$index];
    }

    /**
     * The sort direction `asc` or `desc` in any case, otherwise the default.
     *
     * @template T of string|int|float|bool|null
     *
     * @param InputBag<T> $query
     */
    public static function sortDirection(InputBag $query, string $key, string $default): string
    {
        $direction = strtolower(self::text($query, $key));

        return \in_array($direction, ['asc', 'desc'], true) ? $direction : $default;
    }

    /**
     * A calendar date as `Y-m-d`. The year 0000 is invalid, because PostgreSQL does not know it.
     */
    public static function parseDate(mixed $value): ?string
    {
        $text = self::parseText($value);
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $text);

        return false !== $date && $date->format('Y-m-d') === $text && !str_starts_with($text, '0000') ? $text : null;
    }

    private static function parseInt(mixed $value): ?int
    {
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
