<?php

declare(strict_types=1);

namespace App\Tests\Kpi\Unit\Application\Service;

use App\Kpi\Application\Service\KpiDashboardService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The static rules of the KPI row. Cards and chart are tested with the database in KpiDashboardServiceCardsTest.
 */
final class KpiDashboardServiceTest extends TestCase
{
    #[DataProvider('providePercentChanges')]
    public function testPercentChangeIsRoundedToOneDecimalAndMissingWithoutPreviousValue(int $current, int $previous, ?float $expected): void
    {
        $change = KpiDashboardService::percentChange($current, $previous);

        self::assertSame($expected, $change);
    }

    /**
     * @return iterable<string, array{int, int, ?float}>
     */
    public static function providePercentChanges(): iterable
    {
        yield '300 after 200' => [300, 200, 50.0];
        yield '200 after 300, -33.33 rounded' => [200, 300, -33.3];
        yield 'unchanged' => [7, 7, 0.0];
        yield 'no previous value' => [10, 0, null];
    }

    #[DataProvider('providePeriodQueries')]
    public function testPeriodFromQueryAcceptsOnlyTheOfferedPeriods(string $query, int $expected): void
    {
        $period = KpiDashboardService::periodFromQuery($query);

        self::assertSame($expected, $period);
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function providePeriodQueries(): iterable
    {
        yield '30' => ['30', 30];
        yield '90' => ['90', 90];
        yield '365' => ['365', 365];
        yield 'empty falls back to 30' => ['', 30];
        yield 'not offered falls back to 30' => ['7', 30];
        yield 'not a number falls back to 30' => ['abc', 30];
    }
}
