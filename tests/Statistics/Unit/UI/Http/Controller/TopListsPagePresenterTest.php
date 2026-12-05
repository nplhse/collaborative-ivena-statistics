<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\UI\Http\Controller;

use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\Application\DTO\StatisticsFilterPeriod;
use App\Statistics\Application\DTO\StatisticsFilterScope;
use App\Statistics\Application\DTO\StatisticWidget;
use App\Statistics\Application\DTO\StatisticWidgetType;
use App\Statistics\Application\TopList\TopListCatalogCrossReference;
use App\Statistics\Application\TopList\TopListComparisonAssembler;
use App\Statistics\Application\TopList\TopListDefinitionInterface;
use App\Statistics\Application\TopList\TopListLimit;
use App\Statistics\Application\TopList\TopListRankedRow;
use App\Statistics\Application\TopList\TopListRanking;
use App\Statistics\Benchmarking\Application\BenchmarkSelectionQueryBuilder;
use App\Statistics\Benchmarking\UI\Form\BenchmarkSelectionFormDataFactory;
use App\Statistics\UI\Http\Controller\TopListsPagePresenter;
use App\Statistics\UI\Http\Controller\TopListsRequestModel;
use App\Statistics\UI\Http\Navigation\StatisticsNavigationUrlBuilder;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\UX\Pagination\Test\PaginatorFactory;

final class TopListsPagePresenterTest extends TestCase
{
    public function testAddsLimitFooterAndSelectUrls(): void
    {
        $router = $this->createStub(UrlGeneratorInterface::class);
        $router->method('generate')->willReturnCallback(
            static fn (string $routeName, array $params): string => sprintf('%s?%s', $routeName, http_build_query($params)),
        );
        $presenter = $this->presenter($router);

        $request = new Request(query: ['scope' => 'public', 'report' => 'top_diagnoses', 'limit' => '10']);
        $ranking = new TopListRanking([
            new TopListRankedRow('1', 'STEMI', 4, 100.0, 1, 1),
        ], 4);
        $topLists = [$this->definition('top_diagnoses')];
        $requestModel = new TopListsRequestModel('top_diagnoses', TopListLimit::of(10));

        $model = $presenter->present($request, $topLists[0], $requestModel, $ranking, $topLists);

        self::assertSame(10, $model->currentLimit);
        self::assertSame(25, $model->currentPageSize);
        self::assertArrayHasKey('top_diagnoses', $model->topListSelectUrls);
        self::assertStringContainsString('app_stats_top_lists_show', $model->topListSelectUrls['top_diagnoses']);
        self::assertStringContainsString('app_stats_top_lists?', $model->indexUrl);
        self::assertStringNotContainsString('report=', $model->indexUrl);
        self::assertStringContainsString('app_stats_top_lists_export_csv', $model->exportCsvUrl);
        self::assertStringContainsString('limit=10', $model->exportCsvUrl);
        self::assertStringNotContainsString('page=', $model->exportCsvUrl);
        self::assertStringNotContainsString('per_page=', $model->exportCsvUrl);
        self::assertSame('app_explore_indication_list?', $model->catalogListUrl);
        self::assertNotNull($model->topListWidget);
        self::assertArrayHasKey('rankingDepth', $model->topListWidget->payload);
        self::assertSame(10, $model->topListWidget->payload['rankingDepth']['current']);
        self::assertArrayHasKey('limitFooter', $model->topListWidget->payload);
        self::assertSame(25, $model->topListWidget->payload['limitFooter']['current']);
        self::assertArrayHasKey(100, $model->limitUrls);
        self::assertArrayHasKey('all', $model->limitUrls);
        self::assertArrayHasKey(50, $model->pageSizeUrls);
        self::assertStringContainsString('per_page=50', $model->pageSizeUrls[50]);
        self::assertFalse($model->compareEnabled);
        self::assertNotNull($model->paginator);
        self::assertFalse($model->paginator->hasPrevious() || $model->paginator->hasNext());
    }

    public function testBuildsFormDataForBothComparisonSides(): void
    {
        $router = $this->createStub(UrlGeneratorInterface::class);
        $router->method('generate')->willReturnCallback(
            static fn (string $routeName, array $params): string => sprintf('%s?%s', $routeName, http_build_query($params)),
        );
        $presenter = $this->presenter($router);

        $request = new Request(query: ['scope' => 'public', 'period' => 'last_12_months', 'compare' => '1']);
        $ranking = new TopListRanking([
            new TopListRankedRow('1', 'STEMI', 4, 100.0, 1, 1, '11111111-1111-4111-8111-111111111111'),
        ], 4);
        $topLists = [$this->definition('top_diagnoses')];
        $requestModel = new TopListsRequestModel('top_diagnoses', TopListLimit::of(10), compare: true);
        $primaryFilter = new StatisticsFilter(StatisticsFilterScope::Public, null, null, StatisticsFilterPeriod::Last12Months);
        $comparisonFilter = new StatisticsFilter(
            StatisticsFilterScope::State,
            null,
            null,
            StatisticsFilterPeriod::Year,
            2024,
            stateId: 3,
        );
        $comparison = new TopListComparisonAssembler()->assemble($ranking, $ranking);

        $model = $presenter->present(
            $request,
            $topLists[0],
            $requestModel,
            $ranking,
            $topLists,
            $comparison,
            $primaryFilter,
            $comparisonFilter,
            'All assignments',
            'Last 12 months',
            'Hessen',
            '2024',
        );

        self::assertTrue($model->compareEnabled);
        self::assertNotNull($model->primaryFormData);
        self::assertSame('public', $model->primaryFormData->scopeGroup);
        self::assertSame('last_12_months', $model->primaryFormData->period);
        self::assertNotNull($model->comparisonFormData);
        self::assertSame('state', $model->comparisonFormData->scopeGroup);
        self::assertSame('3', $model->comparisonFormData->scopeDetail);
        self::assertSame('year', $model->comparisonFormData->period);
        self::assertSame(2024, $model->comparisonFormData->periodYear);
        self::assertNotSame('', $model->compareSwapUrl);
        self::assertStringContainsString('compare=1', $model->compareSwapUrl);
        self::assertStringContainsString('scope=state%3A3', $model->compareSwapUrl);
        self::assertStringContainsString('comparison_scope=public', $model->compareSwapUrl);
        self::assertNotSame('', $model->compareContinueWithBUrl);
        self::assertStringContainsString('scope=state%3A3', $model->compareContinueWithBUrl);
        self::assertStringNotContainsString('compare=1', $model->compareContinueWithBUrl);
        self::assertStringNotContainsString('comparison_scope=', $model->compareContinueWithBUrl);
        self::assertNotNull($model->comparison);
        self::assertNotNull($model->comparison->rowsA[0]->labelTarget);
        self::assertSame('app_explore_indication_show', $model->comparison->rowsA[0]->labelTarget->route);
        self::assertFalse($model->comparison->rowsA[0]->labelTarget->mergeRequestQuery);
    }

    public function testBuildsComparisonFormDataOnSingleListForLaunchDialog(): void
    {
        $router = $this->createStub(UrlGeneratorInterface::class);
        $router->method('generate')->willReturnCallback(
            static fn (string $routeName, array $params): string => sprintf('%s?%s', $routeName, http_build_query($params)),
        );
        $presenter = $this->presenter($router);

        $request = new Request(query: ['scope' => 'public', 'period' => 'last_12_months']);
        $ranking = new TopListRanking([], 0);
        $topLists = [$this->definition('top_diagnoses')];
        $requestModel = new TopListsRequestModel('top_diagnoses', TopListLimit::of(10));
        $primaryFilter = new StatisticsFilter(StatisticsFilterScope::Public, null, null, StatisticsFilterPeriod::Last12Months);
        $comparisonFilter = new StatisticsFilter(
            StatisticsFilterScope::HospitalCohort,
            null,
            null,
            StatisticsFilterPeriod::Last12Months,
        );

        $model = $presenter->present(
            $request,
            $topLists[0],
            $requestModel,
            $ranking,
            $topLists,
            null,
            $primaryFilter,
            $comparisonFilter,
        );

        self::assertFalse($model->compareEnabled);
        self::assertNotNull($model->primaryFormData);
        self::assertNotNull($model->comparisonFormData);
        self::assertSame('hospital_cohort', $model->comparisonFormData->scopeGroup);
    }

    public function testPaginatesRankingWhenRowCountExceedsPageSize(): void
    {
        $router = $this->createStub(UrlGeneratorInterface::class);
        $router->method('generate')->willReturnCallback(
            static fn (string $routeName, array $params): string => sprintf('%s?%s', $routeName, http_build_query($params)),
        );
        $presenter = $this->presenter($router);

        $rows = [];
        for ($i = 1; $i <= 30; ++$i) {
            $rows[] = new TopListRankedRow((string) $i, 'Item '.$i, $i, 1.0, $i, $i);
        }
        $ranking = new TopListRanking($rows, 465);
        $slicedRanking = null;
        $definition = $this->definition('top_diagnoses', static function (TopListRanking $display) use (&$slicedRanking): StatisticWidget {
            $slicedRanking = $display;

            return new StatisticWidget(StatisticWidgetType::Table, 'top_list', ['rows' => []], null, []);
        });
        $request = new Request(query: ['scope' => 'public', 'limit' => '100', 'per_page' => '25', 'page' => '2']);
        $requestModel = new TopListsRequestModel('top_diagnoses', TopListLimit::of(100), 2, false, 25);

        $model = $presenter->present($request, $definition, $requestModel, $ranking, [$definition]);

        self::assertSame(100, $model->currentLimit);
        self::assertSame(25, $model->currentPageSize);
        self::assertNotNull($model->paginator);
        self::assertTrue($model->paginator->hasPrevious() || $model->paginator->hasNext());
        self::assertSame(2, $model->paginator->getCurrentPage());
        self::assertSame(2, $model->paginator->getTotalPages());
        self::assertInstanceOf(TopListRanking::class, $slicedRanking);
        self::assertCount(5, $slicedRanking->rows);
        self::assertSame(26, $slicedRanking->rows[0]->rank);
    }

    /**
     * @param (callable(TopListRanking): StatisticWidget)|null $toTableWidget
     */
    private function definition(string $key, ?callable $toTableWidget = null): TopListDefinitionInterface
    {
        $definition = $this->createStub(TopListDefinitionInterface::class);
        $definition->method('key')->willReturn($key);
        $definition->method('labelTranslationKey')->willReturn('label.'.$key);
        $definition->method('descriptionTranslationKey')->willReturn('description.'.$key);
        $definition->method('tableLabelColumnTranslationKey')->willReturn('label.column.'.$key);
        $definition->method('allowedLimits')->willReturn([
            TopListLimit::of(10),
            TopListLimit::of(25),
            TopListLimit::of(50),
            TopListLimit::of(100),
            TopListLimit::all(),
        ]);
        $definition->method('toTableWidget')->willReturnCallback(
            $toTableWidget ?? static fn (): StatisticWidget => new StatisticWidget(StatisticWidgetType::Table, 'top_list', ['rows' => []], null, []),
        );

        return $definition;
    }

    private function presenter(UrlGeneratorInterface $router): TopListsPagePresenter
    {
        return new TopListsPagePresenter(
            new StatisticsNavigationUrlBuilder($router),
            new BenchmarkSelectionFormDataFactory(new MockClock('2026-05-15 10:00:00')),
            new BenchmarkSelectionQueryBuilder(),
            new TopListCatalogCrossReference(),
            PaginatorFactory::create(urlGenerator: $router),
        );
    }
}
