<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\Mapping;

use App\Statistics\Application\Mapping\StatisticsTransportTimeSql;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use Doctrine\DBAL\Connection;

/**
 * #1787: mean, median and percentiles only use valid transport times (arrival not before creation).
 */
final class StatisticsTransportTimeSqlQueryTest extends DatabaseKernelTestCase
{
    public function testNegativeDurationsAreLeftOutOfMeanAndMedian(): void
    {
        // 9 allocations with +15 min and 1 with -10 min: with the negative row the mean would be 12.5.
        $rows = array_merge(array_fill(0, 9, 15), [-10]);

        self::assertSame([15.0, 15.0, 9], $this->aggregate($rows));
    }

    public function testZeroMinutesIsAValidTransportTime(): void
    {
        // 0 and 20 minutes: mean 10.0, median 10.0, 2 valid rows.
        self::assertSame([10.0, 10.0, 2], $this->aggregate([0, 20]));
    }

    public function testOnlyNegativeDurationsGiveNoValue(): void
    {
        self::assertSame([null, null, 0], $this->aggregate([-5, -1]));
    }

    public function testAliasedExpressionFollowsTheSameRule(): void
    {
        self::assertSame([15.0, 15.0, 1], $this->aggregate([15, -10], 'asp'));
    }

    /**
     * @param list<int> $durations minutes from created_at to arrival_at
     *
     * @return array{?float, ?float, int} mean, median, valid rows
     */
    private function aggregate(array $durations, ?string $alias = null): array
    {
        $values = [];
        foreach ($durations as $minutes) {
            $values[] = sprintf("(TIMESTAMP '2025-03-01 08:00:00', TIMESTAMP '2025-03-01 08:00:00' + INTERVAL '%d minutes')", $minutes);
        }
        $table = $alias ?? 't';

        $connection = self::getContainer()->get(Connection::class);
        $row = $connection->fetchNumeric(sprintf(
            'SELECT %s, %s, COUNT(%s) FROM (VALUES %s) AS %s(created_at, arrival_at)',
            StatisticsTransportTimeSql::meanPreciseMinutes($alias),
            StatisticsTransportTimeSql::medianPreciseMinutes($alias),
            StatisticsTransportTimeSql::preciseMinutesExpression($alias),
            implode(', ', $values),
            $table,
        ));
        self::assertIsArray($row);

        return [
            null === $row[0] ? null : round((float) $row[0], 1),
            null === $row[1] ? null : round((float) $row[1], 1),
            (int) $row[2],
        ];
    }
}
