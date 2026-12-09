<?php

declare(strict_types=1);

namespace App\Shared\UI\Twig\DataTable;

/**
 * Search and sort for a DataTable whose rows are computed in PHP (a few dozen rows, e.g. one row per hospital
 * with counts, #1402). Lists that come from the database search and sort in their query instead.
 *
 * The sort key must be one of the allowed keys, otherwise the default applies. Empty values (null) sort last
 * in both directions; equal values keep the order of `name` and then `id`, so pages do not change between
 * requests.
 */
final class DataTableArrayRows
{
    /**
     * @template T of array<string, mixed>
     *
     * @param list<T>      $rows
     * @param list<string> $sortKeys
     *
     * @return list<T>
     */
    public static function apply(array $rows, string $search, string $sortBy, string $orderBy, array $sortKeys, string $defaultSortBy, string $searchKey = 'name'): array
    {
        $needle = mb_strtolower(trim($search));
        if ('' !== $needle) {
            $rows = array_values(array_filter(
                $rows,
                static fn (array $row): bool => str_contains(mb_strtolower(self::text($row[$searchKey] ?? null)), $needle),
            ));
        }

        $key = \in_array($sortBy, $sortKeys, true) ? $sortBy : $defaultSortBy;
        $direction = 'desc' === strtolower($orderBy) ? -1 : 1;

        usort($rows, static function (array $a, array $b) use ($key, $direction): int {
            $left = $a[$key] ?? null;
            $right = $b[$key] ?? null;
            if (null === $left xor null === $right) {
                return null === $left ? 1 : -1;
            }

            $order = $direction * self::compare($left, $right);
            if (0 !== $order) {
                return $order;
            }

            return self::compare($a['name'] ?? null, $b['name'] ?? null) ?: self::compare($a['id'] ?? null, $b['id'] ?? null);
        });

        return $rows;
    }

    private static function compare(mixed $left, mixed $right): int
    {
        if (\is_string($left) && \is_string($right)) {
            return mb_strtolower($left) <=> mb_strtolower($right);
        }

        return $left <=> $right;
    }

    private static function text(mixed $value): string
    {
        return \is_scalar($value) || $value instanceof \Stringable ? (string) $value : '';
    }
}
