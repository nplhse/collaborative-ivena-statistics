<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\Benchmarking\UI\Http\Controller;

use App\Statistics\Application\Contract\ProjectionEarliestDateProviderInterface;
use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\Application\DTO\StatisticsFilterPeriod;
use App\Statistics\Application\DTO\StatisticsFilterScope;
use App\Statistics\Application\StatisticsPeriodNavigation;
use App\Statistics\Benchmarking\UI\Http\Controller\BenchmarkComparisonPeriodViewModelFactory;
use App\Statistics\UI\Http\Controller\OverviewPeriodViewModel;
use App\Statistics\UI\Http\Controller\PeriodSelectionViewModelFactory;
use App\Statistics\UI\Http\Navigation\StatisticsNavigationUrlBuilder;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Today is 2026-05-15 and the first projected allocation is from 2024-03-10, so a period may start between
 * 2024-03-01 and today. The URLs keep the request query and set the comparison period parameters.
 */
final class BenchmarkComparisonPeriodViewModelFactoryTest extends TestCase
{
    private const string ROUTE = 'app_stats_benchmarking';
    private const string URL = self::ROUTE.'?scope=public&comparison_period=';

    public function testThePrimaryMenuLinksEveryPeriodModeAndStartsAtTodayForCalendarModes(): void
    {
        $model = $this->create(['scope' => 'public', 'comparison_period' => 'all'], $this->filter(StatisticsFilterPeriod::AllTime));

        self::assertSame([
            ['all', 'stats.filter.period.all', self::URL.'all', true],
            ['last_12_months', 'stats.filter.period.last_12_months', self::URL.'last_12_months', false],
            ['year', 'stats.filter.period.year', self::URL.'year&comparison_year=2026', false],
            ['quarter', 'stats.filter.period.quarter', self::URL.'quarter&comparison_year=2026&comparison_quarter=2', false],
            ['month', 'stats.filter.period.month', self::URL.'month&comparison_year=2026&comparison_month=5', false],
        ], array_map(
            static fn (array $item): array => [$item['key'], $item['label'], $item['url'], $item['active']],
            $model->primaryMenu,
        ));
    }

    public function testAllTimeHasNeitherSecondaryPickerNorStepNavigation(): void
    {
        $model = $this->create(['scope' => 'public', 'comparison_period' => 'all'], $this->filter(StatisticsFilterPeriod::AllTime));

        self::assertSame('stats.filter.period.all', $model->headingLabel);
        self::assertSame('stats.filter.period.all', $model->primaryDropdownLabel);
        self::assertNull($model->secondaryDropdownLabel);
        self::assertFalse($model->showSecondaryPicker);
        self::assertSame([], $model->secondaryMenu);
        self::assertFalse($model->showNavigation);
        self::assertNull($model->previousUrl);
        self::assertNull($model->nextUrl);
    }

    public function testAYearListsTheYearsWithDataAndStepsOnlyWithinThem(): void
    {
        $model = $this->create(
            ['scope' => 'public', 'comparison_period' => 'year', 'comparison_year' => '2025'],
            $this->filter(StatisticsFilterPeriod::Year, year: 2025),
        );

        self::assertSame('2025', $model->headingLabel);
        self::assertSame('stats.filter.period.year', $model->primaryDropdownLabel);
        self::assertSame('2025', $model->secondaryDropdownLabel);
        self::assertSame([
            ['2026', self::URL.'year&comparison_year=2026', false],
            ['2025', self::URL.'year&comparison_year=2025', true],
            ['2024', self::URL.'year&comparison_year=2024', false],
        ], $this->secondary($model));
        // 2024 starts before the first allocation month (2024-03), so there is no previous year.
        self::assertNull($model->previousUrl);
        self::assertFalse($model->previousEnabled);
        self::assertSame(self::URL.'year&comparison_year=2026', $model->nextUrl);
        self::assertSame('2026', $model->nextLabel);
        self::assertTrue($model->nextEnabled);
        self::assertTrue($model->showNavigation);
    }

    public function testAQuarterListsTheFourQuartersOfItsYearAndStopsBeforeTheFuture(): void
    {
        $model = $this->create(
            ['scope' => 'public', 'comparison_period' => 'quarter', 'comparison_year' => '2026', 'comparison_quarter' => '2'],
            $this->filter(StatisticsFilterPeriod::Quarter, year: 2026, quarter: 2),
        );

        self::assertSame('Q2 2026', $model->headingLabel);
        self::assertSame([
            ['Q1 2026', self::URL.'quarter&comparison_year=2026&comparison_quarter=1', false],
            ['Q2 2026', self::URL.'quarter&comparison_year=2026&comparison_quarter=2', true],
            ['Q3 2026', self::URL.'quarter&comparison_year=2026&comparison_quarter=3', false],
            ['Q4 2026', self::URL.'quarter&comparison_year=2026&comparison_quarter=4', false],
        ], $this->secondary($model));
        self::assertSame(self::URL.'quarter&comparison_year=2026&comparison_quarter=1', $model->previousUrl);
        self::assertSame('Q1 2026', $model->previousLabel);
        // Q3 2026 starts after today.
        self::assertNull($model->nextUrl);
        self::assertFalse($model->nextEnabled);
    }

    public function testAMonthListsTheTwelveMonthsOfItsYearAndStopsBeforeTheFuture(): void
    {
        $model = $this->create(
            ['scope' => 'public', 'comparison_period' => 'month', 'comparison_year' => '2026', 'comparison_month' => '5'],
            $this->filter(StatisticsFilterPeriod::Month, year: 2026, month: 5),
        );

        self::assertSame('May 2026', $model->headingLabel);
        self::assertCount(12, $model->secondaryMenu);
        self::assertSame(['January 2026', self::URL.'month&comparison_year=2026&comparison_month=1', false], $this->secondary($model)[0]);
        self::assertSame(['May 2026', self::URL.'month&comparison_year=2026&comparison_month=5', true], $this->secondary($model)[4]);
        self::assertSame(self::URL.'month&comparison_year=2026&comparison_month=4', $model->previousUrl);
        self::assertSame('April 2026', $model->previousLabel);
        self::assertNull($model->nextUrl);
    }

    /**
     * @param array<string, string> $query
     */
    private function create(array $query, StatisticsFilter $filter): OverviewPeriodViewModel
    {
        $clock = new MockClock('2026-05-15 10:00:00');
        $earliest = $this->createStub(ProjectionEarliestDateProviderInterface::class);
        $earliest->method('getEarliestCreatedAt')->willReturn(new \DateTimeImmutable('2024-03-10 08:00:00'));

        $router = $this->createStub(UrlGeneratorInterface::class);
        $router->method('generate')->willReturnCallback(
            static fn (string $route, array $params): string => $route.'?'.http_build_query($params),
        );

        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(
            static fn (string $id, array $parameters = [], ?string $domain = null, ?string $locale = null): string => match (true) {
                'statistics' !== $domain || 'en' !== $locale => 'unexpected domain or locale',
                'stats.dashboard.heading.quarter' === $id => sprintf('Q%s %s', $parameters['quarter'], $parameters['year']),
                default => $id,
            },
        );

        return new BenchmarkComparisonPeriodViewModelFactory(new PeriodSelectionViewModelFactory(
            new StatisticsPeriodNavigation($earliest, $clock),
            new StatisticsNavigationUrlBuilder($router),
            $translator,
            $clock,
        ))->create(new Request(query: $query), self::ROUTE, $filter);
    }

    private function filter(StatisticsFilterPeriod $period, ?int $year = null, ?int $month = null, ?int $quarter = null): StatisticsFilter
    {
        return new StatisticsFilter(StatisticsFilterScope::Public, null, null, $period, $year, $month, $quarter);
    }

    /**
     * @return list<array{string, string, bool}>
     */
    private function secondary(OverviewPeriodViewModel $model): array
    {
        return array_map(static fn (array $item): array => [$item['label'], $item['url'], $item['active']], $model->secondaryMenu);
    }
}
