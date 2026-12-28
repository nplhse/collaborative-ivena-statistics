<?php

declare(strict_types=1);

namespace App\Statistics\Application;

final class ChartBucketMapper
{
    /**
     * @param array<int, array{year: int, month: int, count: int}> $rows
     *
     * @return array<string,int>
     */
    public function monthRowsToBucketCounts(array $rows): array
    {
        $counts = [];
        foreach ($rows as $row) {
            $counts[sprintf('%04d-%02d', $row['year'], $row['month'])] = $row['count'];
        }

        return $counts;
    }
}
