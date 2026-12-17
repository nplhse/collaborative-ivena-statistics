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
}
