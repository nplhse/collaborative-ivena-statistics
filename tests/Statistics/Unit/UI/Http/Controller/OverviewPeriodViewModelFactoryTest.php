<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\UI\Http\Controller;

use App\Statistics\Application\Contract\ProjectionEarliestDateProviderInterface;
use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\Application\DTO\StatisticsFilterPeriod;
use App\Statistics\Application\DTO\StatisticsFilterScope;
use App\Statistics\Application\StatisticsPeriodNavigation;
use App\Statistics\UI\Http\Controller\OverviewPeriodViewModelFactory;
use App\Statistics\UI\Http\Controller\PeriodSelectionViewModelFactory;
use App\Statistics\UI\Http\Navigation\StatisticsNavigationUrlBuilder;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Translation\IdentityTranslator;

/**
 * The menus themselves are covered by BenchmarkComparisonPeriodViewModelFactoryTest. Here the links must set the
 * period of the page and leave the comparison period of the request as it is.
 */
final class OverviewPeriodViewModelFactoryTest extends TestCase
{
    public function testThePrimaryMenuChangesOnlyThePeriodOfThePage(): void
    {
        $clock = new MockClock('2026-05-15 10:00:00');
        $earliest = $this->createStub(ProjectionEarliestDateProviderInterface::class);
        $earliest->method('getEarliestCreatedAt')->willReturn(new \DateTimeImmutable('2024-03-10 08:00:00'));
        $router = $this->createStub(UrlGeneratorInterface::class);
        $router->method('generate')->willReturnCallback(
            static fn (string $route, array $params): string => http_build_query($params),
        );
        $factory = new OverviewPeriodViewModelFactory(new PeriodSelectionViewModelFactory(
            new StatisticsPeriodNavigation($earliest, $clock),
            new StatisticsNavigationUrlBuilder($router),
            new IdentityTranslator(),
            $clock,
        ));

        $model = $factory->create(
            new Request(query: ['comparison_year' => '2024', 'period' => 'quarter', 'year' => '2025', 'quarter' => '3']),
            'app_stats_dashboard',
            new StatisticsFilter(StatisticsFilterScope::Public, null, null, StatisticsFilterPeriod::Quarter, 2025, null, 3),
        );

        self::assertSame([
            'all' => 'comparison_year=2024&period=all',
            'last_12_months' => 'comparison_year=2024&period=last_12_months',
            'year' => 'comparison_year=2024&period=year&year=2025',
            'quarter' => 'comparison_year=2024&period=quarter&year=2025&quarter=3',
            'month' => 'comparison_year=2024&period=month&year=2025&month=5',
        ], array_column($model->primaryMenu, 'url', 'key'));
    }
}
