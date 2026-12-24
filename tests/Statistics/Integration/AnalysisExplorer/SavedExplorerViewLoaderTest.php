<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\AnalysisExplorer;

use App\Encounter\Domain\Enum\EncounterGrantAction;
use App\Statistics\AnalysisExplorer\Application\SavedExplorerViewLoader;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDataSourceKey;
use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\Application\DTO\StatisticsFilterPeriod;
use App\Statistics\Application\DTO\StatisticsFilterScope;
use App\Statistics\Domain\Entity\SavedExplorerView;
use App\Statistics\Infrastructure\Repository\SavedExplorerViewRepository;
use App\Tests\Statistics\Support\SeedsExplorerSystemViewsTrait;
use App\Tests\Support\Encounter\EncounterTestFixtures;
use App\User\Domain\Factory\UserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class SavedExplorerViewLoaderTest extends KernelTestCase
{
    use EncounterTestFixtures;
    use SeedsExplorerSystemViewsTrait;

    private SavedExplorerViewLoader $loader;

    private SavedExplorerViewRepository $repository;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $this->loader = $container->get(SavedExplorerViewLoader::class);
        $this->repository = $container->get(SavedExplorerViewRepository::class);
        $this->seedExplorerSystemViews('allocations-over-time', 'allocations-by-year', 'gender-over-time', 'hospitals-by-tier', 'urgency-distribution');
    }

    public function testLoadBySlugReturnsSavedConfig(): void
    {
        $filter = $this->publicFilter();
        $result = $this->loader->load('gender-over-time', $filter, null);

        self::assertFalse($result->notFound);
        self::assertFalse($result->usedFallback);
        self::assertSame('time', $result->state['query']['rows']['dimension'] ?? null);
        self::assertSame('calendar_month', $result->state['query']['rows']['grain'] ?? null);
        self::assertSame('gender', $result->state['query']['columns']['dimension'] ?? null);
        self::assertSame('grouped_bar', $result->state['presentation']['chartType'] ?? null);
    }

    public function testLoadByNumericId(): void
    {
        $view = $this->repository->findBySlug('allocations-by-year');
        self::assertInstanceOf(SavedExplorerView::class, $view);

        $result = $this->loader->load((string) $view->getId(), $this->publicFilter(), null);

        self::assertFalse($result->notFound);
        self::assertSame('year', $result->state['query']['rows']['grain'] ?? null);
        self::assertSame('line', $result->state['presentation']['chartType'] ?? null);
    }

    public function testHospitalSystemViewLoadsWithoutExplicitDataSource(): void
    {
        $result = $this->loader->load('hospitals-by-tier', $this->publicFilter(), null);

        self::assertFalse($result->notFound);
        self::assertFalse($result->usedFallback);
        self::assertSame('hospitals', $result->state['dataSource'] ?? null);
        self::assertSame('hospital_tier', $result->state['query']['rows']['dimension'] ?? null);
    }

    public function testExplicitDataSourceMismatchFallsBack(): void
    {
        $result = $this->loader->load(
            'hospitals-by-tier',
            $this->publicFilter(),
            null,
            AnalysisDataSourceKey::Allocations,
        );

        self::assertTrue($result->usedFallback);
        self::assertSame(['stats.analysis_explorer.saved_view.data_source_mismatch'], $result->warnings);
        self::assertSame('allocations', $result->state['dataSource'] ?? null);
    }

    public function testUnknownViewIsNotFound(): void
    {
        $result = $this->loader->load('missing-view', $this->publicFilter(), null);

        self::assertTrue($result->notFound);
    }

    public function testInvalidConfigUsesFallbackWithWarning(): void
    {
        $view = $this->repository->findBySlug('urgency-distribution');
        self::assertInstanceOf(SavedExplorerView::class, $view);

        $view->update(
            title: $view->getTitle(),
            category: $view->getCategory(),
            configJson: ['broken' => true],
            description: $view->getDescription(),
        );
        $this->repository->save($view);

        $result = $this->loader->load('urgency-distribution', $this->publicFilter(), null);

        self::assertTrue($result->usedFallback);
        self::assertSame(['stats.analysis_explorer.saved_view.invalid_config'], $result->warnings);
        self::assertSame('time', $result->state['query']['rows']['dimension'] ?? null);
    }

    public function testFilterOverlayKeepsStoredScopeUnlessPageScopeIsRequested(): void
    {
        $filter = new StatisticsFilter(
            scope: StatisticsFilterScope::Public,
            hospitalId: null,
            cohortType: null,
            period: StatisticsFilterPeriod::Year,
            referenceYear: 2024,
        );

        $stored = $this->loader->load('allocations-over-time', $filter, null);
        self::assertSame('last_12_months', $stored->state['query']['period']['type'] ?? null);

        $copied = $this->loader->load('allocations-over-time', $filter, null, null, false, true);
        self::assertSame('year', $copied->state['query']['period']['type'] ?? null);
        self::assertSame(2024, $copied->state['query']['period']['year'] ?? null);
    }

    public function testPublicViewIsReadableByOtherParticipantsOnly(): void
    {
        $owner = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $participant = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $guest = UserFactory::createOne(['roles' => ['ROLE_USER']]);
        $config = $this->repository->findBySlug('allocations-over-time')?->getConfigJson() ?? [];

        $view = new SavedExplorerView(
            slug: null,
            title: 'Public view',
            category: 'My views',
            configJson: $config,
            isSystem: false,
        );
        $view->setCreatedBy($owner);
        $view->setVisibility(\App\Statistics\GenericAnalysis\Domain\Enum\AnalysisViewVisibility::Public);
        $this->repository->save($view);
        self::assertNotNull($view->getId());

        $hidden = $this->loader->load((string) $view->getId(), $this->publicFilter(), $participant);
        self::assertTrue($hidden->notFound);

        $visible = $this->loader->load((string) $view->getId(), $this->publicFilter(), $participant, null, true);
        self::assertFalse($visible->notFound);

        $guestResult = $this->loader->load((string) $view->getId(), $this->publicFilter(), $guest);
        self::assertTrue($guestResult->notFound);
    }

    public function testSystemViewStateTitleIsLocalized(): void
    {
        $result = $this->loader->load('allocations-over-time', $this->publicFilter(), null);

        self::assertFalse($result->notFound);
        self::assertSame('Allocations over time', $result->state['title'] ?? null);
    }

    public function testForeignUserViewIsNotFoundForOtherUsers(): void
    {
        $owner = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $other = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);

        $view = new SavedExplorerView(
            slug: null,
            title: 'Private view',
            category: 'My views',
            configJson: $this->repository->findBySlug('allocations-over-time')?->getConfigJson() ?? [],
            isSystem: false,
        );
        $view->setCreatedBy($owner);
        $this->repository->save($view);
        self::assertNotNull($view->getId());

        $result = $this->loader->load((string) $view->getId(), $this->publicFilter(), $other);

        self::assertTrue($result->notFound);
    }

    public function testLegacyV2ConfigWithSingularMetricLoadsAndUpgradesState(): void
    {
        $owner = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $view = new SavedExplorerView(
            slug: 'legacy-v2-singular-metric',
            title: 'Legacy v2 view',
            category: 'Test',
            configJson: [
                'schemaVersion' => 2,
                'dataSource' => 'allocations',
                'query' => [
                    'scope' => ['group' => 'public', 'detail' => null],
                    'period' => ['type' => 'last_12_months', 'year' => null, 'quarter' => null, 'month' => null],
                    'metric' => 'allocation_count',
                    'dimension' => 'time',
                    'grain' => 'month',
                ],
                'presentation' => ['mode' => 'chart', 'chartType' => 'bar'],
                'title' => 'Allocations over time',
            ],
            isSystem: false,
        );
        $view->setCreatedBy($owner);
        $this->repository->save($view);

        $result = $this->loader->load('legacy-v2-singular-metric', $this->publicFilter(), $owner);

        self::assertFalse($result->notFound);
        self::assertFalse($result->usedFallback);
        self::assertSame(5, $result->state['schemaVersion'] ?? null);
        self::assertSame(['allocation_count'], $result->state['query']['metrics'] ?? null);
        self::assertSame('allocation_count', $result->state['query']['visualMetric'] ?? null);
        self::assertSame('time', $result->state['query']['rows']['dimension'] ?? null);
        self::assertSame('month', $result->state['query']['rows']['grain'] ?? null);
        self::assertSame([], $result->state['query']['filters'] ?? null);
    }

    public function testLegacyViewWithoutFiltersLoadsWithEmptyFilters(): void
    {
        $owner = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $view = new SavedExplorerView(
            slug: 'legacy-without-filters',
            title: 'Legacy without filters',
            category: 'Test',
            configJson: [
                'schemaVersion' => 3,
                'dataSource' => 'allocations',
                'query' => [
                    'scope' => ['group' => 'public', 'detail' => null],
                    'period' => ['type' => 'last_12_months', 'year' => null, 'quarter' => null, 'month' => null],
                    'metrics' => ['allocation_count'],
                    'visualMetric' => 'allocation_count',
                    'rows' => ['dimension' => 'time', 'grain' => 'month'],
                ],
                'presentation' => ['mode' => 'chart', 'chartType' => 'bar'],
                'title' => 'Allocations over time',
            ],
            isSystem: false,
        );
        $view->setCreatedBy($owner);
        $this->repository->save($view);

        $result = $this->loader->load('legacy-without-filters', $this->publicFilter(), $owner);

        self::assertFalse($result->notFound);
        self::assertSame([], $result->state['query']['filters'] ?? []);
    }

    /**
     * Explorer filters never come from URL input (#2047): an unknown filter dimension in a stored view makes the
     * mapper throw, and the loader answers with the default analysis and the invalid-config notice.
     */
    public function testUnknownFilterDimensionUsesFallbackWithWarning(): void
    {
        $owner = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $view = new SavedExplorerView(
            slug: 'unknown-filter-dimension',
            title: 'Unknown filter dimension',
            category: 'Test',
            configJson: [
                'schemaVersion' => 3,
                'dataSource' => 'allocations',
                'query' => [
                    'scope' => ['group' => 'public', 'detail' => null],
                    'period' => ['type' => 'last_12_months', 'year' => null, 'quarter' => null, 'month' => null],
                    'metrics' => ['allocation_count'],
                    'visualMetric' => 'allocation_count',
                    'rows' => ['dimension' => 'urgency', 'grain' => 'total'],
                    'filters' => [
                        ['dimensionKey' => 'no_such_dimension', 'operator' => 'equals', 'value' => 1],
                    ],
                ],
                'presentation' => ['mode' => 'chart', 'chartType' => 'bar'],
                'title' => 'Allocations by urgency',
            ],
            isSystem: false,
        );
        $view->setCreatedBy($owner);
        $this->repository->save($view);

        $result = $this->loader->load('unknown-filter-dimension', $this->publicFilter(), $owner);

        self::assertFalse($result->notFound);
        self::assertTrue($result->usedFallback);
        self::assertSame(['stats.analysis_explorer.saved_view.invalid_config'], $result->warnings);
        self::assertSame($view, $result->view);
        self::assertSame('time', $result->state['query']['rows']['dimension'] ?? null, 'the default analysis, not the stored urgency view');
        self::assertSame([], $result->state['query']['filters'] ?? []);
    }

    /**
     * @param array<string, mixed> $query
     */
    #[DataProvider('pluginQueries')]
    public function testAViewWithAPluginDimensionOrMeasureNeedsTheGrantAndStaysStored(array $query): void
    {
        $viewer = $this->user();
        $hospital = $this->hospital($viewer);
        $config = [
            'schemaVersion' => 5,
            'dataSource' => 'allocations',
            'query' => [
                'scope' => ['group' => 'my_hospitals', 'detail' => (string) $hospital->getId()],
                'period' => ['type' => 'last_12_months', 'year' => null, 'quarter' => null, 'month' => null],
                'metrics' => ['allocation_count'],
                'visualMetric' => 'allocation_count',
                'rows' => ['dimension' => 'urgency', 'grain' => 'total'],
                ...$query,
            ],
            'presentation' => ['chartType' => 'bar'],
            'title' => 'Plugin view',
        ];
        $view = new SavedExplorerView(slug: 'plugin-view', title: 'Plugin view', category: 'Test', configJson: $config);
        $view->setCreatedBy($viewer);
        $this->repository->save($view);

        $result = $this->loader->load('plugin-view', $this->publicFilter(), $viewer);
        self::assertTrue($result->usedFallback);
        self::assertSame(['stats.analysis_explorer.saved_view.unavailable'], $result->warnings);
        self::assertSame('time', $result->state['query']['rows']['dimension']);
        self::assertSame($config, $view->getConfigJson());

        $this->encounterGrant($hospital, $viewer, [EncounterGrantAction::ViewCases], 'inpatient_stay');
        $result = $this->loader->load('plugin-view', $this->publicFilter(), $viewer);
        self::assertFalse($result->usedFallback);
        self::assertSame([], $result->warnings);
        foreach ($query as $key => $value) {
            self::assertSame($value, $result->state['query'][$key]);
        }
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function pluginQueries(): iterable
    {
        yield 'rows' => [['rows' => ['dimension' => 'inpatient_stay.linkage', 'grain' => 'total']]];
        yield 'columns' => [['columns' => ['dimension' => 'inpatient_stay.linkage', 'grain' => 'total']]];
        yield 'measure' => [['metrics' => ['measure_distribution'], 'visualMetric' => 'measure_distribution', 'measure' => 'inpatient_stay.length_of_stay']];
    }

    private function publicFilter(): StatisticsFilter
    {
        return new StatisticsFilter(
            scope: StatisticsFilterScope::Public,
            hospitalId: null,
            cohortType: null,
            period: StatisticsFilterPeriod::Last12Months,
        );
    }
}
