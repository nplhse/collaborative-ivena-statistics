<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\UI\Http\Navigation;

use App\Statistics\Application\DTO\StatisticWidgetNavigationTarget;
use App\Statistics\Application\StatisticsQueryKeys;
use App\Statistics\UI\Http\Navigation\StatisticsNavigationUrlBuilder;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class StatisticsNavigationUrlBuilderTest extends TestCase
{
    public function testBuildParamsRemovesDependentKeysAndAppliesReplacements(): void
    {
        $router = $this->createMock(UrlGeneratorInterface::class);
        $router
            ->expects(self::once())
            ->method('generate')
            ->with(
                'app_stats_benchmarking',
                self::callback(static fn (array $params): bool => 'public' === ($params['scope'] ?? null)
                    && !isset($params['hospital'])
                    && 'last_12_months' === ($params['period'] ?? null)),
            )
            ->willReturn('/statistics/benchmarking?scope=public&period=last_12_months');

        $builder = new StatisticsNavigationUrlBuilder($router);
        $request = Request::create('/statistics/benchmarking', Request::METHOD_GET, [
            'scope' => 'hospital',
            'hospital' => '5',
            'period' => 'last_12_months',
            'geo_segment' => 'origin:15',
            'geo_profile' => 'urgency',
        ]);

        $params = $builder->buildParams(
            $request,
            'app_stats_benchmarking',
            [StatisticsQueryKeys::SCOPE => 'public'],
            StatisticsQueryKeys::REMOVE_SCOPE_DEPENDENT,
        );

        self::assertSame('public', $params['scope']);
        self::assertSame('last_12_months', $params['period']);
        self::assertArrayNotHasKey('hospital', $params);
        self::assertArrayNotHasKey('geo_segment', $params);
        self::assertArrayNotHasKey('geo_profile', $params);
    }

    public function testBuildFromTargetPassesExplorerViewSlugToRouter(): void
    {
        $router = $this->createMock(UrlGeneratorInterface::class);
        $router
            ->expects(self::once())
            ->method('generate')
            ->with(
                'app_stats_analysis_explorer_view',
                self::callback(static fn (array $params): bool => 'allocations-over-time' === ($params['view'] ?? null)),
            )
            ->willReturn('/statistics/analysis/explorer/allocations-over-time');

        $builder = new StatisticsNavigationUrlBuilder($router);
        $request = Request::create('/statistics/?scope=public&period=all');
        $target = new StatisticWidgetNavigationTarget(
            'stats.nav.example',
            'app_stats_analysis_explorer_view',
            ['view' => 'allocations-over-time'],
        );

        $builder->buildFromTarget($request, $target);
    }

    /**
     * #1875: a saved explorer view opened from a page keeps the page's scope and period; other targets do not get the flag.
     *
     * @return iterable<string, array{string, array<string, string>, array<string, string>}>
     */
    public static function targetParams(): iterable
    {
        yield 'explorer view' => ['app_stats_analysis_explorer_view', ['view' => 'gender-distribution'], ['view' => 'gender-distribution', 'usePageScope' => '1', 'scope' => 'hospital:3', 'period' => 'quarter', 'year' => '2025', 'quarter' => '1']];
        yield 'other page' => ['app_stats_top_lists_show', ['report' => 'top_departments'], ['report' => 'top_departments', 'scope' => 'hospital:3', 'period' => 'quarter', 'year' => '2025', 'quarter' => '1']];
    }

    /**
     * @param array<string, string> $targetParams
     * @param array<string, string> $expected
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('targetParams')]
    public function testBuildFromTargetKeepsThePageScopeForExplorerViews(string $route, array $targetParams, array $expected): void
    {
        $router = $this->createMock(UrlGeneratorInterface::class);
        $router->expects(self::once())->method('generate')->with($route, $expected)->willReturn('/url');

        $request = Request::create('/statistics/?scope=hospital:3&period=quarter&year=2025&quarter=1');
        new StatisticsNavigationUrlBuilder($router)->buildFromTarget($request, new StatisticWidgetNavigationTarget('stats.nav.example', $route, $targetParams));
    }

    public function testBuildFromTargetSkipsRequestQueryWhenMergeDisabled(): void
    {
        $router = $this->createMock(UrlGeneratorInterface::class);
        $router
            ->expects(self::once())
            ->method('generate')
            ->with('app_explore_department_show', ['publicId' => '11111111-1111-4111-8111-111111111111'])
            ->willReturn('/explore/department/11111111-1111-4111-8111-111111111111');

        $builder = new StatisticsNavigationUrlBuilder($router);
        $request = Request::create('/statistics/top-lists/top_departments?scope=public&period=last_12_months');
        $target = new StatisticWidgetNavigationTarget(
            'stats.top_lists.nav.catalog_entry',
            'app_explore_department_show',
            ['publicId' => '11111111-1111-4111-8111-111111111111'],
            mergeRequestQuery: false,
        );

        $builder->buildFromTarget($request, $target);
    }
}
