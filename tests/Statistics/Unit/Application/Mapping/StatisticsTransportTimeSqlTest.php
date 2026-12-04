<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\Application\Mapping;

use App\Statistics\Application\Mapping\StatisticsTransportTimeSql;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class StatisticsTransportTimeSqlTest extends TestCase
{
    public function testPreciseMinutesExpressionWithoutAlias(): void
    {
        self::assertSame(
            'CASE WHEN arrival_at >= created_at THEN EXTRACT(EPOCH FROM (arrival_at - created_at)) / 60.0 END',
            StatisticsTransportTimeSql::preciseMinutesExpression(),
        );
    }

    public function testPreciseMinutesExpressionWithAlias(): void
    {
        self::assertSame(
            'CASE WHEN asp.arrival_at >= asp.created_at THEN EXTRACT(EPOCH FROM (asp.arrival_at - asp.created_at)) / 60.0 END',
            StatisticsTransportTimeSql::preciseMinutesExpression('asp'),
        );
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function aggregateHelpers(): iterable
    {
        yield 'median without alias' => [StatisticsTransportTimeSql::medianPreciseMinutes(), StatisticsTransportTimeSql::PRECISE_MINUTES_EXPRESSION];
        yield 'median with alias' => [StatisticsTransportTimeSql::medianPreciseMinutes('asp'), 'EXTRACT(EPOCH FROM (asp.arrival_at - asp.created_at))'];
        yield 'mean' => [StatisticsTransportTimeSql::meanPreciseMinutes(), 'AVG(CASE WHEN arrival_at >= created_at THEN EXTRACT(EPOCH FROM (arrival_at - created_at))'];
        yield 'percentile' => [StatisticsTransportTimeSql::percentilePreciseMinutes(0.25), 'PERCENTILE_CONT(0.25)'];
    }

    #[DataProvider('aggregateHelpers')]
    public function testAggregateHelpersUsePreciseExpression(string $sql, string $expectedPart): void
    {
        self::assertStringContainsString($expectedPart, $sql);
    }

    /**
     * @return iterable<string, array{?string, string}>
     */
    public static function validConditions(): iterable
    {
        yield 'without alias' => [null, 'arrival_at >= created_at'];
        yield 'with alias' => ['asp', 'asp.arrival_at >= asp.created_at'];
    }

    #[DataProvider('validConditions')]
    public function testValidCondition(?string $alias, string $expected): void
    {
        $condition = StatisticsTransportTimeSql::validCondition($alias);

        self::assertSame($expected, $condition);
    }
}
