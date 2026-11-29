<?php

declare(strict_types=1);

namespace App\Tests\Engagement\Unit\Application;

use App\Engagement\Application\MonthlyReminderComparisonFilterFactory;
use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\Application\DTO\StatisticsFilterPeriod;
use App\Statistics\Application\DTO\StatisticsFilterScope;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MonthlyReminderComparisonFilterFactoryTest extends TestCase
{
    #[DataProvider('providePeriods')]
    public function testFiltersTheOwnHospitalForThePeriod(StatisticsFilterPeriod $period, ?int $year, ?int $month): void
    {
        $filter = new MonthlyReminderComparisonFilterFactory()->createPrimaryFilter(40, $period, $year, $month);

        self::assertEquals(new StatisticsFilter(StatisticsFilterScope::Hospital, 40, null, $period, $year, $month), $filter);
    }

    /**
     * @return iterable<string, array{StatisticsFilterPeriod, ?int, ?int}>
     */
    public static function providePeriods(): iterable
    {
        yield 'reporting month May 2026' => [StatisticsFilterPeriod::Month, 2026, 5];
        yield 'rolling baseline of the last 12 months' => [StatisticsFilterPeriod::Last12Months, null, null];
    }
}
