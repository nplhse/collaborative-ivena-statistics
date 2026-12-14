<?php

declare(strict_types=1);

namespace App\Shared\UI\Http;

/**
 * Where the browser goes back to after a table preference was saved or reset: the page it came from, without the
 * query keys the stored preference now replaces (columns, order, page size, sort and the paging cursor, also with
 * the `units` prefix of the second table on the hospital pages).
 */
final class DataTablePreferenceReturnUrl
{
    /** @var array<string, list<string>> */
    private const array KEYS_BY_ACTION = [
        'reset' => ['columns', 'columnOrder', 'limit', 'page', 'cursor', 'after', 'before', 'sortBy', 'orderBy', 'unitsColumns', 'unitsColumnOrder', 'unitsLimit', 'unitsPage', 'unitsSort', 'unitsOrder'],
        'reset-columns' => ['columns', 'columnOrder', 'unitsColumns', 'unitsColumnOrder'],
        'reset-sort' => ['sortBy', 'orderBy', 'limit', 'page', 'cursor', 'after', 'before', 'unitsSort', 'unitsOrder', 'unitsLimit', 'unitsPage'],
    ];

    /** Saving removes the same keys except the sort of the main table (`sortBy`, `orderBy`), which stays as it was. */
    private const array KEYS_ON_SAVE = ['columns', 'columnOrder', 'limit', 'page', 'cursor', 'after', 'before', 'unitsColumns', 'unitsColumnOrder', 'unitsLimit', 'unitsPage', 'unitsSort', 'unitsOrder'];

    public static function after(string $action, string $url): string
    {
        $parts = parse_url($url);
        if (false === $parts) {
            return '/';
        }

        $query = [];
        if (isset($parts['query'])) {
            parse_str($parts['query'], $query);
        }
        foreach (self::KEYS_BY_ACTION[$action] ?? self::KEYS_ON_SAVE as $key) {
            unset($query[$key]);
        }

        $scheme = $parts['scheme'] ?? null;
        $host = $parts['host'] ?? null;
        $base = \is_string($scheme) && '' !== $scheme && \is_string($host) && '' !== $host
            ? $scheme.'://'.$host.(isset($parts['port']) ? ':'.$parts['port'] : '')
            : '';
        $path = $parts['path'] ?? '/';
        $queryString = http_build_query($query);

        return $base.$path.('' === $queryString ? '' : '?'.$queryString);
    }
}
