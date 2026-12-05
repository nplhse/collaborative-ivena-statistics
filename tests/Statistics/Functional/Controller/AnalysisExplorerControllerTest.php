<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Functional\Controller;

use App\Allocation\Infrastructure\Factory\AllocationFactory;
use App\Allocation\Infrastructure\Factory\AssignmentFactory;
use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\IndicationNormalizedFactory;
use App\Allocation\Infrastructure\Factory\IndicationRawFactory;
use App\Allocation\Infrastructure\Factory\InfectionFactory;
use App\Allocation\Infrastructure\Factory\OccasionFactory;
use App\Allocation\Infrastructure\Factory\SpecialityFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Statistics\Domain\Entity\SavedExplorerView;
use App\Statistics\GenericAnalysis\Domain\Enum\AnalysisViewVisibility;
use App\Statistics\Infrastructure\Repository\SavedExplorerViewRepository;
use App\Tests\Statistics\Support\SeedsExplorerSystemViewsTrait;
use App\Tests\Support\Security\InteractsWithAuthenticatedUser;
use App\Tests\Support\Statistics\RefreshesStatisticsFunctionalDataTrait;
use App\User\Domain\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

#[ResetDatabase]
final class AnalysisExplorerControllerTest extends WebTestCase
{
    use Factories;
    use InteractsWithAuthenticatedUser;
    use RefreshesStatisticsFunctionalDataTrait;
    use SeedsExplorerSystemViewsTrait;

    public function testExplorerRendersHospitalsWithAvgBedsMetric(): void
    {
        $client = $this->createClientAsRoleUser();
        HospitalFactory::createOne(['name' => 'Beds Hospital', 'beds' => 120]);
        $client->followRedirects(true);

        $client->request(
            Request::METHOD_GET,
            '/statistics/analysis/explorer?dataSource=hospitals&scope=public&period=last_12_months',
        );

        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('[data-testid="stats-analysis-explorer-table"]');
        $this->assertSelectorExists('[data-testid="stats-analysis-explorer-additional-table-metrics-field"]');
    }

    public function testExplorerRendersHospitalsDataSource(): void
    {
        $client = $this->createClientAsRoleUser();
        HospitalFactory::createOne(['name' => 'Explorer Hospital Master']);
        $client->followRedirects(true);

        $client->request(
            Request::METHOD_GET,
            '/statistics/analysis/explorer?dataSource=hospitals&scope=public&period=last_12_months',
        );

        $this->assertResponseIsSuccessful();
        $this->assertSelectorNotExists('[data-testid="stats-analysis-explorer-data-source-switcher"]');
        $this->assertSelectorExists('[data-testid="stats-analysis-explorer-chart-card"]');
        $this->assertSelectorExists('[data-testid="stats-analysis-explorer-table"]');
    }

    public function testHospitalSavedViewOpensWithoutDataSourceParam(): void
    {
        $client = $this->createClientAsRoleUser();
        $this->seedExplorerSystemViews('hospitals-by-tier');
        HospitalFactory::createOne(['name' => 'Tier Hospital']);
        $client->followRedirects(true);

        $client->request(
            Request::METHOD_GET,
            '/statistics/analysis/explorer/hospitals-by-tier?scope=public&period=last_12_months',
        );

        $this->assertResponseIsSuccessful();
        $this->assertSelectorNotExists('[data-testid="stats-analysis-explorer-config-warning"]');
        $this->assertSelectorNotExists('[data-testid="stats-analysis-explorer-data-source-switcher"]');
        $this->assertSelectorTextContains('[data-testid="stats-analysis-explorer-title"]', 'Hospitals by tier');
        $this->assertSelectorExists('[data-testid="stats-analysis-explorer-chart-card"]');
    }

    public function testHospitalBedsDistributionSavedViewRendersBoxPlotTable(): void
    {
        $client = $this->createClientAsRoleUser();
        $this->seedExplorerSystemViews('beds-distribution-by-tier');
        // Three hospitals of a seed user: the distribution passes the comparison rule for a non-admin viewer (#1859).
        $owner = UserFactory::createOne();
        foreach ([80, 120, 300] as $i => $beds) {
            HospitalFactory::createOne(['name' => 'Box Plot Hospital '.$i, 'beds' => $beds, 'owner' => $owner, 'createdBy' => $owner]);
        }
        $client->followRedirects(true);

        $client->request(
            Request::METHOD_GET,
            '/statistics/analysis/explorer/beds-distribution-by-tier?scope=public&period=last_12_months',
        );

        $this->assertResponseIsSuccessful();
        $this->assertSelectorNotExists('[data-testid="stats-analysis-explorer-config-warning"]');
        $this->assertSelectorTextContains('[data-testid="stats-analysis-explorer-title"]', 'Beds distribution by tier');
        $this->assertSelectorExists('[data-testid="stats-analysis-explorer-chart-card"]');
        $this->assertSelectorExists('[data-generic-analysis-chart-default-type-value="box_plot"]');
        $this->assertSelectorExists('[data-testid="stats-analysis-explorer-table"]');
    }

    public function testTransportTimeDistributionSavedViewRendersBoxPlotTable(): void
    {
        $client = $this->createClientAsRoleUser();
        $this->seedExplorerSystemViews('transport-time-distribution-by-urgency');
        $this->seedProjectionWithAllocation(arrivalAt: new \DateTimeImmutable('today 00:20'));
        $client->followRedirects(true);

        $client->request(
            Request::METHOD_GET,
            '/statistics/analysis/explorer/transport-time-distribution-by-urgency?scope=public&period=last_12_months',
        );

        $this->assertResponseIsSuccessful();
        $this->assertSelectorNotExists('[data-testid="stats-analysis-explorer-config-warning"]');
        $this->assertSelectorTextContains(
            '[data-testid="stats-analysis-explorer-title"]',
            'Transport time distribution by urgency',
        );
        $this->assertSelectorExists('[data-testid="stats-analysis-explorer-chart-card"]');
        $this->assertSelectorExists('[data-generic-analysis-chart-default-type-value="box_plot"]');
        $this->assertSelectorExists('[data-testid="stats-analysis-explorer-table"]');
    }

    public function testHospitalCompareSavedViewOpensWithoutFormCycleError(): void
    {
        $client = $this->createClientAsRoleUser();
        $this->seedExplorerSystemViews('hospitals-by-tier-compare');
        HospitalFactory::createOne(['name' => 'Compare Hospital', 'isParticipating' => true]);
        $client->followRedirects(true);

        $client->request(
            Request::METHOD_GET,
            '/statistics/analysis/explorer/hospitals-by-tier-compare?scope=public&period=last_12_months',
        );

        $this->assertResponseIsSuccessful();
        $this->assertSelectorNotExists('[data-testid="stats-analysis-explorer-config-warning"]');
        $this->assertSelectorTextContains(
            '[data-testid="stats-analysis-explorer-title"]',
            'Hospitals by tier (participation compare)',
        );
        $this->assertSelectorExists('[data-testid="stats-analysis-explorer-chart-card"]');
    }

    public function testInvalidDataSourceFallsBackToAllocations(): void
    {
        $client = $this->createClientAsRoleUser();
        $this->seedProjectionWithAllocation();
        $client->followRedirects(true);

        $client->request(
            Request::METHOD_GET,
            '/statistics/analysis/explorer?dataSource=unknown&scope=public&period=last_12_months',
        );

        $this->assertResponseIsSuccessful();
        $this->assertSelectorNotExists('[data-testid="stats-analysis-explorer-data-source-switcher"]');
        $this->assertSelectorTextContains('[data-testid="stats-analysis-explorer-summary"]', 'Allocations');
    }

    public function testExplorerRendersAllocationsOverTimeChart(): void
    {
        $client = $this->createClientAsRoleUser();
        $this->seedProjectionWithAllocation();
        $client->followRedirects(true);

        $crawler = $client->request(
            Request::METHOD_GET,
            '/statistics/analysis/explorer?scope=public&period=last_12_months',
        );

        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('[data-testid="stats-analysis-explorer-title"]');
        $this->assertSelectorExists('[data-testid="stats-analysis-explorer-chart-card"]');
        $this->assertSelectorExists('[data-testid="stats-analysis-explorer-summary"]');
        $this->assertSelectorTextContains('[data-testid="stats-analysis-explorer-summary"]', 'Allocations');
        $this->assertSelectorTextContains('[data-testid="stats-analysis-explorer-summary"]', 'monthly');

        $chart = $crawler->filter('[data-controller="generic-analysis-chart"]');
        self::assertGreaterThan(0, $chart->count());
        self::assertSame('explorer', $chart->attr('data-generic-analysis-chart-chart-height-profile-value'));

        $specsRaw = $chart->attr('data-generic-analysis-chart-specs-value');
        self::assertNotNull($specsRaw);
        $this->assertStringContainsString('"bar"', $specsRaw);
        $this->assertSelectorExists('[data-testid="stats-analysis-explorer-table"]');
        $this->assertSelectorExists('[data-testid="stats-analysis-explorer-table-scroll"]');
        $this->assertSelectorExists('[data-testid="stats-analysis-explorer-actions"]');
        $this->assertSelectorNotExists('[data-testid="stats-analysis-explorer-library-link"]');
        $this->assertSelectorExists('a[href*="/statistics/analysis/library"]');
        $this->assertSelectorExists('[data-testid="stats-analysis-explorer-edit-open"]');
        $this->assertSelectorExists('[data-testid="stats-analysis-explorer-edit-drawer"]');
        $this->assertSelectorExists('[data-testid="stats-analysis-explorer-edit-section-scope"]');
        $this->assertSelectorExists('[data-testid="stats-analysis-explorer-edit-section-period"]');
        $this->assertSelectorExists('[data-testid="stats-analysis-explorer-edit-section-analysis"]');
        $this->assertSelectorNotExists('[data-testid="stats-scope-primary"]');
        $this->assertSelectorExists('[data-testid="stats-analysis-explorer-table-body"]');
        $this->assertSelectorExists('[data-testid="stats-analysis-explorer-table-footer"]');
    }

    /**
     * @return \Generator<string, array{0: string, 1: string, 2: string}>
     */
    public static function demoViewProvider(): \Generator
    {
        yield 'allocations over time' => ['allocations-over-time', 'Allocations over time', '"line"'];
        yield 'allocations by year' => ['allocations-by-year', 'Allocations by year', '"line"'];
        yield 'gender distribution' => ['gender-distribution', 'Gender distribution', '"bar"'];
        yield 'gender over time' => ['gender-over-time', 'Gender over time', '"grouped_bar"'];
        yield 'urgency distribution' => ['urgency-distribution', 'Urgency distribution', '"bar"'];
        yield 'urgency over time' => ['urgency-over-time', 'Urgency over time', '"stacked_bar"'];
    }

    public function testSystemViewTitleIsLocalizedInGerman(): void
    {
        $client = $this->createClientAsRoleUser();
        $this->seedExplorerSystemViews('allocations-over-time');
        $this->seedProjectionWithAllocation();
        $client->followRedirects(true);

        $client->request(
            Request::METHOD_GET,
            '/locale/switch/de?_target_path=/statistics/analysis/explorer/allocations-over-time?scope=public&period=last_12_months',
        );

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains(
            '[data-testid="stats-analysis-explorer-title"]',
            'Zuweisungen im Zeitverlauf',
        );
    }

    public function testTransportTimeBucketDistributionViewOpensInExplorer(): void
    {
        $client = $this->createClientAsRoleUser();
        $this->seedExplorerSystemViews('transport-time-bucket-distribution');
        $this->seedProjectionWithAllocation(new \DateTimeImmutable('today +30 minutes'));
        $client->followRedirects(true);

        $crawler = $client->request(
            Request::METHOD_GET,
            '/statistics/analysis/explorer/transport-time-bucket-distribution?scope=public&period=last_12_months',
        );

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains(
            '[data-testid="stats-analysis-explorer-title"]',
            'Transport time bucket distribution',
        );
        $this->assertSelectorExists('[data-testid="stats-analysis-explorer-chart-card"]');

        $chart = $crawler->filter('[data-controller="generic-analysis-chart"]');
        self::assertGreaterThan(0, $chart->count());
        $specsRaw = $chart->attr('data-generic-analysis-chart-specs-value');
        self::assertNotNull($specsRaw);
        $this->assertStringContainsString('"bar"', $specsRaw);
    }

    public function testOverviewClinicalResourcesViewOpensInExplorer(): void
    {
        $client = $this->createClientAsRoleUser();
        $this->seedExplorerSystemViews('overview-clinical-resources');
        $this->seedProjectionWithAllocation(requiresResus: true);
        $client->followRedirects(true);

        $crawler = $client->request(
            Request::METHOD_GET,
            '/statistics/analysis/explorer/overview-clinical-resources?scope=public&period=last_12_months',
        );

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains(
            '[data-testid="stats-analysis-explorer-title"]',
            'Clinical resources overview',
        );
        $this->assertSelectorExists('[data-testid="stats-analysis-explorer-edit-section-analysis"]');

        $chart = $crawler->filter('[data-controller="generic-analysis-chart"]');
        self::assertGreaterThan(0, $chart->count());
        $specsRaw = $chart->attr('data-generic-analysis-chart-specs-value');
        self::assertNotNull($specsRaw);
        $this->assertStringContainsString('"bar"', $specsRaw);
        $this->assertStringContainsString('"percentScale":true', $specsRaw);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('demoViewProvider')]
    public function testSavedViewOpensInExplorer(string $slug, string $title, string $chartType): void
    {
        $client = $this->createClientAsRoleUser();
        $this->seedExplorerSystemViews($slug);
        $this->seedProjectionWithAllocation();
        $client->followRedirects(true);

        $crawler = $client->request(
            Request::METHOD_GET,
            sprintf('/statistics/analysis/explorer/%s?scope=public&period=last_12_months', $slug),
        );

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('[data-testid="stats-analysis-explorer-title"]', $title);
        $this->assertSelectorExists('[data-testid="stats-analysis-explorer-chart-card"]');

        $chart = $crawler->filter('[data-controller="generic-analysis-chart"]');
        self::assertGreaterThan(0, $chart->count());
        self::assertSame('explorer', $chart->attr('data-generic-analysis-chart-chart-height-profile-value'));
        $specsRaw = $chart->attr('data-generic-analysis-chart-specs-value');
        self::assertNotNull($specsRaw);
        $this->assertStringContainsString($chartType, $specsRaw);
    }

    public function testUnknownSavedViewReturnsNotFound(): void
    {
        $client = $this->createClientAsRoleUser();
        $this->seedExplorerSystemViews('allocations-over-time');

        $client->request(
            Request::METHOD_GET,
            '/statistics/analysis/explorer/unknown-view?scope=public&period=last_12_months',
        );

        $this->assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testInvalidSavedConfigShowsWarningAndDefaultAnalysis(): void
    {
        $client = $this->createClientAsRoleUser();
        $this->seedExplorerSystemViews('urgency-distribution');
        $this->seedProjectionWithAllocation();

        $repository = self::getContainer()->get(SavedExplorerViewRepository::class);
        $view = $repository->findBySlug('urgency-distribution');
        self::assertInstanceOf(SavedExplorerView::class, $view);
        $view->update(
            title: $view->getTitle(),
            category: $view->getCategory(),
            configJson: ['invalid' => true],
            description: $view->getDescription(),
        );
        $repository->save($view);

        $client->followRedirects(true);
        $client->request(
            Request::METHOD_GET,
            '/statistics/analysis/explorer/urgency-distribution?scope=public&period=last_12_months',
        );

        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('[data-testid="stats-analysis-explorer-config-warning"]');
        $this->assertSelectorTextContains(
            '[data-testid="stats-analysis-explorer-config-warning"]',
            'invalid',
        );
        $this->assertSelectorTextContains('[data-testid="stats-analysis-explorer-summary"]', 'Allocations');
    }

    public function testSystemSavedViewShowsSaveAsAndFavoriteForParticipant(): void
    {
        $client = $this->createClientAsParticipant();
        $this->seedExplorerSystemViews('allocations-over-time');
        $this->seedProjectionWithAllocation();
        $client->followRedirects(true);

        $client->request(
            Request::METHOD_GET,
            '/statistics/analysis/explorer/allocations-over-time?scope=public&period=last_12_months',
        );

        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('[data-testid="stats-analysis-explorer-favorite-toggle"]');
        $this->assertSelectorNotExists('[data-testid="stats-analysis-explorer-save"]');
        $this->assertSelectorNotExists('[data-testid="stats-analysis-explorer-private-lock"]');
        $this->assertSelectorNotExists('.page-pretitle');
    }

    public function testPrivateViewLockExplainsThatOnlyTheOwnerCanSeeIt(): void
    {
        $client = self::createClient();
        $owner = $this->loginAsParticipant($client);
        $this->seedProjectionWithAllocation();
        $view = new SavedExplorerView(
            slug: null,
            title: 'Private hint',
            category: 'My views',
            configJson: ['invalid' => true],
            isSystem: false,
            visibility: AnalysisViewVisibility::Private,
        );
        $view->setCreatedBy($owner);
        self::getContainer()->get(SavedExplorerViewRepository::class)->save($view);
        $viewId = $view->getId();
        self::assertNotNull($viewId);

        $client->followRedirects(true);
        $crawler = $client->request(
            Request::METHOD_GET,
            sprintf('/statistics/analysis/explorer/%d?scope=public&period=last_12_months', $viewId),
        );

        $this->assertResponseIsSuccessful();
        $lock = $crawler->filter('[data-testid="stats-analysis-explorer-private-lock"]');
        self::assertCount(1, $lock);
        self::assertSame('Private view that only its owner can see.', $lock->attr('title'));
        self::assertCount(
            1,
            $crawler->filter('h2.page-title > span.d-inline-flex.align-items-center [data-testid="stats-analysis-explorer-private-lock"]'),
        );
        $this->assertSelectorNotExists('.page-pretitle');
    }

    public function testGuideOpensALineChartForTimeSeries(): void
    {
        $client = $this->createClientAsRoleUser();
        $this->seedProjectionWithAllocation();
        $client->followRedirects(true);

        $client->request(
            Request::METHOD_GET,
            '/statistics/analysis/explorer?scope=public&period=last_12_months&guide=time_series&grain=month&metric=allocation_count',
        );

        $this->assertResponseIsSuccessful();
        $this->assertSelectorNotExists('[data-testid="stats-analysis-explorer-config-warning"]');
        $this->assertSelectorExists('[data-testid="stats-analysis-explorer-chart-type-line"].active');
        $this->assertSelectorTextContains('[data-testid="stats-analysis-explorer-summary"]', 'monthly');
    }

    public function testGuideOpensAHeatmapForAMatrix(): void
    {
        $client = $this->createClientAsRoleUser();
        $this->seedProjectionWithAllocation();
        $client->followRedirects(true);

        $client->request(
            Request::METHOD_GET,
            '/statistics/analysis/explorer?scope=public&period=last_12_months&guide=matrix&row=weekday&column=hour&metric=allocation_count',
        );

        $this->assertResponseIsSuccessful();
        $this->assertSelectorNotExists('[data-testid="stats-analysis-explorer-config-warning"]');
        $this->assertSelectorExists('[data-testid="stats-analysis-explorer-chart-type-heatmap"].active');
        $this->assertSelectorTextContains('[data-testid="stats-analysis-explorer-summary"]', 'Weekday');
        $this->assertSelectorTextContains('[data-testid="stats-analysis-explorer-summary"]', 'Hour');
    }

    public function testGuideOpensTheChosenChartMetric(): void
    {
        $client = $this->createClientAsRoleUser();
        $this->seedProjectionWithAllocation();
        $client->followRedirects(true);

        $client->request(
            Request::METHOD_GET,
            '/statistics/analysis/explorer?scope=public&period=last_12_months&guide=distribution&row=urgency&metric=resus_rate',
        );

        $this->assertResponseIsSuccessful();
        $this->assertSelectorNotExists('[data-testid="stats-analysis-explorer-config-warning"]');
        $this->assertSelectorExists('[data-testid="stats-analysis-explorer-chart-type-bar"].active');
        $this->assertSelectorTextContains('[data-testid="stats-analysis-explorer-summary"]', 'Resuscitation room rate');
        $this->assertSelectorNotExists('[data-testid="stats-analysis-explorer-show-percent-field"] input[type="checkbox"][checked]');
    }

    public function testInvalidGuideFallsBackToTheDefaultAnalysis(): void
    {
        $client = $this->createClientAsRoleUser();
        $this->seedProjectionWithAllocation();
        $client->followRedirects(true);

        $client->request(
            Request::METHOD_GET,
            '/statistics/analysis/explorer?scope=public&period=last_12_months&guide=not-a-goal',
        );

        $this->assertResponseIsSuccessful();
        // #1796: the fallback is silent, without a notice.
        $this->assertSelectorNotExists('[data-testid="stats-analysis-explorer-config-warning"]');
        $this->assertSelectorExists('[data-testid="stats-analysis-explorer-chart-type-bar"].active');
        $this->assertSelectorTextContains('[data-testid="stats-analysis-explorer-summary"]', 'monthly');
    }

    public function testExistingAnalyticsViewStillWorks(): void
    {
        $client = $this->createClientAsRoleUser();

        $client->request(
            Request::METHOD_GET,
            '/statistics/analytics/view/allocations_by_month?scope=public&period=last_12_months',
        );

        $this->assertResponseRedirects(
            '/statistics/analysis/explorer/allocations-over-time?scope=public&period=last_12_months',
            301,
        );
    }

    public function testTemporalSavedViewDoesNotShowChartRowLimitControl(): void
    {
        $client = $this->createClientAsRoleUser();
        $this->seedExplorerSystemViews('gender-over-time');
        $this->seedProjectionWithAllocation();
        $client->followRedirects(true);

        $client->request(
            Request::METHOD_GET,
            '/statistics/analysis/explorer/gender-over-time?scope=public&period=last_12_months&chartTop=5',
        );

        $this->assertResponseIsSuccessful();
        $this->assertSelectorNotExists('[data-testid="stats-analysis-explorer-chart-row-limit"]');
    }

    private function seedProjectionWithAllocation(
        ?\DateTimeImmutable $arrivalAt = null,
        ?bool $requiresResus = null,
    ): void {
        $user = UserFactory::createOne(['username' => 'analysis-explorer-test']);
        $state = StateFactory::createOne(['name' => 'Explorer State', 'createdBy' => $user]);
        $dispatchArea = DispatchAreaFactory::createOne(['name' => 'Explorer Dispatch']);
        SpecialityFactory::createOne(['name' => 'Explorer Speciality']);
        DepartmentFactory::createOne(['name' => 'Explorer Department']);
        AssignmentFactory::createOne(['name' => 'Explorer Assignment']);
        OccasionFactory::createOne(['name' => 'Explorer Occasion']);
        InfectionFactory::createOne(['name' => 'Explorer Infection']);
        $raw = IndicationRawFactory::createOne(['name' => 'Explorer Raw']);
        $normalized = IndicationNormalizedFactory::createOne(['name' => 'Explorer Normalized']);
        $allocationAttributes = [
            'createdAt' => new \DateTimeImmutable('today'),
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'indicationRaw' => $raw,
            'indicationNormalized' => $normalized,
        ];
        if ($arrivalAt instanceof \DateTimeImmutable) {
            $allocationAttributes['arrivalAt'] = $arrivalAt;
        }
        if (null !== $requiresResus) {
            $allocationAttributes['requiresResus'] = $requiresResus;
        }
        // One allocation at each of three hospitals: a non-admin viewer's result passes the comparison rule (#1859).
        // Owned and created by the seed user, so none of them is the viewer's own hospital.
        $importIds = [];
        foreach (['Explorer Hospital', 'Explorer Hospital 2', 'Explorer Hospital 3'] as $name) {
            $hospital = HospitalFactory::createOne(['name' => $name, 'owner' => $user, 'createdBy' => $user]);
            $import = ImportFactory::createOne(['name' => $name.' Import', 'hospital' => $hospital, 'createdBy' => $user]);
            $importIds[] = (int) $import->getId();
            AllocationFactory::createOne([...$allocationAttributes, 'import' => $import, 'hospital' => $hospital]);
        }

        $this->rebuildProjectionForImports($importIds);
    }
}
