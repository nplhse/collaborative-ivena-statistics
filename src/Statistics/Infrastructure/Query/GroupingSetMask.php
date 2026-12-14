<?php

declare(strict_types=1);

namespace App\Statistics\Infrastructure\Query;

/**
 * The value of PostgreSQL's `GROUPING(<keys>)` for the rows of one grouping set (#2316): one bit per key, the first
 * key is the highest bit, and a bit is 1 when the set does not group by that key. A query with
 * `GROUP BY GROUPING SETS (...)` selects the rows of one set with `GROUPING(<keys>) = GroupingSetMask::of(...)`.
 */
final class GroupingSetMask
{
    /**
     * @param list<string> $keys    the arguments of GROUPING(), in order
     * @param list<string> $grouped the keys of one grouping set
     */
    public static function of(array $keys, array $grouped): int
    {
        $unknown = array_diff($grouped, $keys);
        if ([] !== $unknown) {
            throw new \InvalidArgumentException(sprintf('Grouping set key "%s" is not an argument of GROUPING().', implode('", "', $unknown)));
        }

        $mask = 0;
        foreach ($keys as $key) {
            $mask = ($mask << 1) | (\in_array($key, $grouped, true) ? 0 : 1);
        }

        return $mask;
    }
}
