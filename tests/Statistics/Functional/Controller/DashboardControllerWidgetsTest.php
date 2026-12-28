<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Functional\Controller;

use App\Allocation\Domain\Enum\AllocationGender;
use App\Allocation\Domain\Enum\AllocationUrgency;
use App\Allocation\Domain\Enum\HospitalLocation;
use App\Allocation\Domain\Enum\HospitalTier;
use App\Allocation\Infrastructure\Factory\AllocationFactory;
use App\Allocation\Infrastructure\Factory\AssignmentFactory;
use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\IndicationNormalizedFactory;
use App\Allocation\Infrastructure\Factory\IndicationRawFactory;
use App\Allocation\Infrastructure\Factory\SpecialityFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Domain\Enum\ImportStatus;
use App\Import\Domain\Enum\ImportType;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Tests\Support\Content\HelpPages;
use App\User\Domain\Factory\UserFactory;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\HttpFoundation\Request;

use function Zenstruck\Foundry\Persistence\flush_after;

#[Group('materialized-view')]
final class DashboardControllerWidgetsTest extends DashboardControllerTestCase
{
    use ClockSensitiveTrait;

    public function testStatisticsOverviewIsDisplayed(): void
    {
        $client = $this->createClientWithOneCase();
        $crawler = $client->request(Request::METHOD_GET, '/statistics/');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorNotExists('[data-testid="stats-filter-bar"]');
        $this->assertSelectorExists('[data-testid="stats-heading-subtitle"]');
        $this->assertSelectorExists('[data-testid="stats-heading-title"]');
        $this->assertSelectorTextContains('[data-testid="stats-heading-subtitle"]', 'Statistics');
        $this->assertSelectorTextContains('[data-testid="stats-heading-title"]', 'Overview');
        $this->assertSelectorExists('[data-testid="stats-executive-dashboard"]');
        $this->assertSelectorExists('[data-testid="stats-hospital-summary"]');
        $this->assertSelectorTextContains('[data-testid="stats-hospital-summary"]', 'Total allocations');
        $this->assertSelectorTextContains('[data-testid="stats-hospital-summary"]', 'Gender distribution');
        $this->assertSelectorTextContains('[data-testid="stats-hospital-summary"]', 'Emergency');
        $this->assertSelectorExists('[data-testid="stats-overview-self-benchmark-frame"]');
        self::assertSame(
            '_top',
            $crawler->filter('[data-testid="stats-overview-self-benchmark-frame"]')->attr('target'),
        );
        self::assertStringContainsString(
            '/statistics/overview/self-benchmark',
            (string) $crawler->filter('[data-testid="stats-overview-self-benchmark-frame"]')->attr('src'),
        );
        $this->assertSelectorExists('[data-testid="stats-overview-self-benchmark-placeholder"]');
        $this->assertSelectorExists('[data-testid="stats-overview-self-benchmark-placeholder"] .placeholder-glow');
        $this->assertSelectorNotExists('[data-testid="stats-executive-kpis"]');
        $this->assertSelectorExists('[data-testid="stats-executive-indications"]');
        $this->assertSelectorExists('[data-testid="stats-overview-top-reports-frame"]');
        self::assertSame(
            '_top',
            $crawler->filter('[data-testid="stats-overview-top-reports-frame"]')->attr('target'),
        );
        $this->assertSelectorExists('[data-testid="stats-overview-top-reports-placeholder"]');
        $this->assertSelectorExists('[data-testid="stats-overview-top-reports-placeholder"] .placeholder-glow');
        $this->assertSelectorNotExists('[data-testid="stats-overview-top-specialities"]');
        $this->assertSelectorExists('[data-testid="stats-overview-time-series"]');
        $this->assertSelectorExists('[data-testid="stats-overview-heatmap"]');
        $this->assertSelectorExists('[data-testid="stats-overview-age-groups"]');
        $this->assertSelectorExists('[data-testid="stats-overview-transport"]');
        $this->assertSelectorExists('[data-testid="stats-overview-transport-time"]');
        $this->assertSelectorNotExists('[data-testid="stats-isochrone-origin-map-frame"]');
        $this->assertSelectorExists('[data-testid="stats-overview-features"]');
        $this->assertSelectorExists('[data-testid="stats-overview-resources"]');
        $this->assertSelectorExists('[data-testid="stats-charts"]');
        $this->assertSelectorExists('[data-testid="stats-data-quality-indicator"]');
        $this->assertSelectorExists('[data-testid="stats-data-quality-drawer"]');
        $this->assertSelectorNotExists('[data-testid="stats-data-quality-dimensions-table"]');
    }

    /**
     * #2356: the overview's charts offer the PNG download; the image takes its context line from the analysis context.
     */
    public function testOverviewChartsOfferTheDownloadAction(): void
    {
        $client = $this->createClientWithOneCase();
        $crawler = $client->request(Request::METHOD_GET, '/statistics/');

        $this->assertResponseIsSuccessful();
        $titles = [];
        foreach (['stats-overview-time-series', 'stats-overview-heatmap', 'stats-overview-transport-time'] as $id) {
            $card = $crawler->filter(\sprintf('[data-testid="%s"]', $id));
            self::assertCount(1, $card->filter('[data-testid="chart-card-download"]'), $id);
            self::assertStringContainsString('chart-download', (string) $card->attr('data-controller'), $id);
            $titles[] = $card->attr('data-chart-download-title-value');
        }
        self::assertSame(['Cases over time', 'Distribution of Cases', 'Transport time'], $titles);
        self::assertNotSame('', (string) $crawler->filter('[data-chart-export-context]')->attr('data-chart-export-context'));
    }

    /** #3000: a section heading groups the cards of one question, so their titles are one level below it. */
    public function testSectionHeadingsGroupTheCards(): void
    {
        $client = $this->createClientWithOneCase();
        $crawler = $client->request(Request::METHOD_GET, '/statistics/');

        $this->assertResponseIsSuccessful();
        $charts = $crawler->filter('[data-testid="stats-charts"]');
        self::assertSame(
            ['Cases over time', 'Distribution over time', 'Patients and care', 'Most frequent entries'],
            $charts->filter('h2')->each(static fn ($heading): string => $heading->text()),
        );
        self::assertSame(
            ['Distribution of Cases', 'Transport time', 'Age groups', 'Clinical features', 'Resources', 'Transport type', 'Top indications'],
            $charts->filter('h3.card-title')->each(static fn ($title): string => $title->text()),
        );
    }

    public function testPrintAndHelpComeLastBeforeTheScope(): void
    {
        $client = $this->createClientAsRoleUser();
        HelpPages::article(HelpPages::root(), 'Statistics overview', '/help/statistics-overview', '<p>Text</p>', 0, ['helpKey' => 'statistics.overview']);

        $crawler = $client->request(Request::METHOD_GET, '/statistics/');

        $this->assertResponseIsSuccessful();
        $actions = $crawler->filter('.btn-list')->reduce(
            static fn ($list): bool => $list->filter('[data-testid="print-action"]')->count() > 0,
        );
        self::assertCount(1, $actions);
        // Header order (#954): the filter first, the utility actions print and help last before the scope.
        $html = $actions->html();
        $positions = [];
        foreach (['statistics-filters-drawer-trigger', 'print-action', 'help-link', 'stats-analysis-context-trigger'] as $testId) {
            $position = strpos($html, 'data-testid="'.$testId.'"');
            self::assertNotFalse($position, $testId);
            $positions[] = $position;
        }

        $sorted = $positions;
        sort($sorted);
        self::assertSame($sorted, $positions);
    }

    public function testOverviewRendersHospitalInsightsWhenBenchmarkDataIsSufficient(): void
    {
        // June (130 cases) is compared with May (100 cases, #1071): both reach the minimum of 100,
        // and the volume change of +30% is an insight. A fixed "now" keeps June a complete month.
        self::mockTime(new \DateTimeImmutable('2026-07-15 12:00:00'));
        // The seed has fewer than three hospitals; administrators are exempt from the comparison rule (#1857).
        $client = $this->createClientAsAdministrator();
        $this->seedOverviewHospitalInsightsScenario();

        $client->request(
            Request::METHOD_GET,
            '/statistics/overview/self-benchmark?scope=public&period=month&year=2026&month=6',
        );

        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('[data-testid="stats-overview-hospital-insights"]');
        $this->assertGreaterThanOrEqual(
            1,
            $client->getCrawler()->filter('[data-testid^="stats-overview-hospital-insight-"]')->count(),
        );
        $this->assertSelectorTextContains('[data-testid="stats-overview-hospital-insight-1"]', '+30.0% allocations compared with the previous month.');
        $this->assertSelectorTextContains('[data-testid="stats-executive-kpi-comparison-period"]', 'Comparison period:');
    }

    public function testOverviewDataQualityIndicatorUsesProgressivePrefetch(): void
    {
        $client = $this->createClientAsRoleUser();
        $crawler = $client->request(Request::METHOD_GET, '/statistics/?scope=public&period=all');

        $this->assertResponseIsSuccessful();

        $wrapper = $crawler->filter('[data-controller="data-quality-indicator"]');
        self::assertGreaterThan(0, $wrapper->count());
        self::assertStringContainsString(
            '/statistics/data-quality/drawer',
            (string) $wrapper->attr('data-data-quality-indicator-url-value'),
        );
        self::assertGreaterThan(
            0,
            $crawler->filter('[data-data-quality-indicator-target="badge"]')->count(),
        );
    }

    public function testOverviewRendersPortalNavigationLinks(): void
    {
        $client = $this->createClientWithOneCase();
        $crawler = $client->request(Request::METHOD_GET, '/statistics/?scope=public&period=all');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorNotExists('[data-testid="stats-cross-nav-overview-benchmarking"]');
        $this->assertSelectorExists('[data-testid="stats-cross-nav-overview-time-series"]');
        $this->assertSelectorExists('[data-testid="stats-cross-nav-overview-heatmap-hour"]');
        $this->assertSelectorExists('[data-testid="stats-cross-nav-overview-heatmap-weekday"]');
        $this->assertSelectorExists('[data-testid="stats-cross-nav-overview-age-groups"]');
        $this->assertSelectorExists('[data-testid="stats-cross-nav-overview-gender"]');
        $this->assertSelectorExists('[data-testid="stats-cross-nav-overview-urgency"]');
        $this->assertSelectorExists('[data-testid="stats-cross-nav-overview-resources"]');
        $this->assertSelectorExists('[data-testid="stats-cross-nav-overview-indicators"]');
        $this->assertSelectorTextContains('[data-testid="stats-cross-nav-overview-time-series"]', 'Cases over time');
        $this->assertSelectorTextContains('[data-testid="stats-cross-nav-overview-age-groups"]', 'Age groups');
        self::assertStringContainsString(
            'age-group-distribution',
            (string) $crawler->filter('[data-testid="stats-cross-nav-overview-age-groups"]')->attr('href'),
        );
        self::assertStringContainsString(
            'usePageScope=1',
            (string) $crawler->filter('[data-testid="stats-cross-nav-overview-age-groups"]')->attr('href'),
        );
        $this->assertSelectorTextContains('[data-testid="stats-cross-nav-overview-resources"]', 'Resources');
        $this->assertSelectorTextContains('[data-testid="stats-cross-nav-overview-indicators"]', 'Clinical features');
    }

    public function testOverviewResourcesAndClinicalFeaturesLinkToComparisonExplorerViews(): void
    {
        $client = $this->createClientWithOneCase();
        $crawler = $client->request(Request::METHOD_GET, '/statistics/?scope=public&period=all');

        $this->assertResponseIsSuccessful();

        $resourcesHref = (string) $crawler->filter('[data-testid="stats-cross-nav-overview-resources"]')->attr('href');
        self::assertStringContainsString('/statistics/analysis/explorer/overview-clinical-resources', $resourcesHref);
        self::assertStringContainsString('period=last_12_months', $resourcesHref);

        $clinicalHref = (string) $crawler->filter('[data-testid="stats-cross-nav-overview-indicators"]')->attr('href');
        self::assertStringContainsString('/statistics/analysis/explorer/overview-clinical-features', $clinicalHref);
        self::assertStringContainsString('period=last_12_months', $clinicalHref);
    }

    public function testOverviewTopReportsLazyEndpointRendersAllCards(): void
    {
        $client = $this->createClientAsRoleUser();
        $client->request(
            Request::METHOD_GET,
            '/statistics/overview/top-reports?scope=public&period=month&year=2025&month=6',
        );

        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('turbo-frame#stats-overview-top-reports');
        $this->assertSelectorExists('[data-testid="stats-overview-top-specialities"]');
        $this->assertSelectorExists('[data-testid="stats-overview-top-departments"]');
        $this->assertSelectorExists('[data-testid="stats-overview-top-assignments"]');
        $this->assertSelectorExists('[data-testid="stats-overview-top-occasions"]');
        $this->assertSelectorExists('[data-testid="stats-overview-top-infections"]');
        $this->assertSelectorExists('[data-testid="stats-overview-top-secondary-indications"]');
    }

    public function testOverviewSelfBenchmarkLazyEndpointRendersKpis(): void
    {
        $client = $this->createClientAsRoleUser();
        $crawler = $client->request(
            Request::METHOD_GET,
            '/statistics/overview/self-benchmark?scope=public&period=month&year=2025&month=6',
        );

        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('turbo-frame#stats-overview-self-benchmark');
        $this->assertSelectorExists('[data-testid="stats-executive-kpis"]');
        $this->assertCount(6, $crawler->filter('[data-testid="stats-executive-kpis"] .card'));
        $this->assertSelectorExists('[data-testid="stats-executive-kpi-cases_per_day"]');
        $this->assertSelectorExists('[data-testid="stats-executive-kpi-median_age"]');
        $this->assertSelectorExists('[data-testid="stats-executive-kpi-age_80_plus"]');
        $this->assertSelectorExists('[data-testid="stats-executive-kpi-night_daytime"]');
        $this->assertSelectorExists('[data-testid="stats-executive-kpi-weekend"]');
        $this->assertSelectorExists('[data-testid="stats-executive-kpi-mean_transport"]');
    }

    public function testDataQualityDrawerEndpointRendersDimensions(): void
    {
        $client = $this->createClientAsRoleUser();
        $client->request(
            Request::METHOD_GET,
            '/statistics/data-quality/drawer?scope=public&period=month&year=2025&month=6',
        );

        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('[data-testid="stats-data-quality-dimensions-table"]');
    }

    public function testOverviewHeatmapToggleMarkupAndPayload(): void
    {
        $client = $this->createClientWithOneCase();
        $crawler = $client->request(
            Request::METHOD_GET,
            '/statistics/?scope=public&period=last_12_months',
        );

        $this->assertResponseIsSuccessful();

        $shiftButton = $crawler->filter('[data-testid="stats-overview-heatmap"] [data-indication-dashboard-charts-target="heatmapModeShift"]');
        $this->assertCount(1, $shiftButton);
        self::assertSame(
            'indication-dashboard-charts#setHeatmapMode',
            $shiftButton->attr('data-action'),
        );
        self::assertSame('shift', $shiftButton->attr('data-indication-dashboard-charts-mode-param'));

        self::assertSame('Cases', $crawler->filter('[data-testid="stats-charts"]')->attr('data-indication-dashboard-charts-cases-label-value'));
        $payloadRaw = (string) $crawler->filter('[data-testid="stats-charts"]')->attr('data-indication-dashboard-charts-payload-value');
        /** @var array<string, mixed> $payload */
        $payload = json_decode(html_entity_decode($payloadRaw, ENT_QUOTES), true, flags: JSON_THROW_ON_ERROR);
        self::assertArrayHasKey('heatmapDayTime', $payload);
        self::assertArrayHasKey('heatmapShift', $payload);
        self::assertNotSame(
            $payload['heatmapDayTime']['columnLabels'] ?? [],
            $payload['heatmapShift']['columnLabels'] ?? [],
        );
    }

    public function testOverviewFeatureAndResourceCardsHaveRows(): void
    {
        $client = $this->createClientWithOneCase();
        $crawler = $client->request(Request::METHOD_GET, '/statistics/?scope=public&period=month&year=2025&month=6');

        $this->assertResponseIsSuccessful();
        $this->assertCount(7, $crawler->filter('[data-testid="stats-overview-features"] .progress'));
        $this->assertCount(2, $crawler->filter('[data-testid="stats-overview-resources"] .progress'));
    }

    /**
     * The cards need at least one case (#2996). One hospital fails the comparison rule for participants (#1857), so
     * the viewer is an administrator.
     */
    private function createClientWithOneCase(): KernelBrowser
    {
        self::mockTime(new \DateTimeImmutable('2025-07-15 12:00:00'));
        $client = $this->createClientAsAdministrator();
        self::getContainer()->get(Connection::class)->insert('allocation_stats_projection', [
            'id' => 1,
            'import_id' => 1,
            'hospital_id' => (int) HospitalFactory::createOne()->getId(),
            'state_id' => 1,
            'dispatch_area_id' => 1,
            'speciality_id' => 1,
            'department_id' => 1,
            'assignment_id' => 1,
            'created_at' => '2025-06-10 10:00:00',
            'arrival_at' => '2025-06-10 10:30:00',
            'created_year' => 2025,
            'created_quarter' => 2,
            'created_month' => 6,
            'created_week' => 24,
            'created_day' => 10,
            'created_weekday' => 2,
            'created_hour' => 10,
            'day_time_bucket_code' => 1,
            'shift_bucket_code' => 1,
            'transport_time_minutes' => 30,
            'urgency_code' => 1,
            'age' => 45,
        ]);
        $this->refreshOverviewMaterializedViews();

        return $client;
    }

    private function seedOverviewHospitalInsightsScenario(): void
    {
        $user = UserFactory::createOne(['username' => 'overview-insights-'.bin2hex(random_bytes(4))]);
        $state = StateFactory::createOne(['name' => 'OverviewInsightsState']);
        $dispatchArea = DispatchAreaFactory::createOne(['name' => 'OverviewInsightsDispatch', 'state' => $state]);
        $hospital = HospitalFactory::createOne([
            'name' => 'OverviewInsightsHospital',
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'tier' => HospitalTier::FULL,
            'location' => HospitalLocation::URBAN,
        ]);

        // Every relation is passed explicitly, so the 570 allocations do not each look up random related rows.
        $related = [
            'speciality' => SpecialityFactory::createOne(['name' => 'OverviewInsightsSpec']),
            'department' => DepartmentFactory::createOne(['name' => 'OverviewInsightsDept']),
            'assignment' => AssignmentFactory::createOne(['name' => 'OverviewInsightsAssign']),
            'indicationRaw' => IndicationRawFactory::createOne(['name' => 'OverviewInsightsRaw', 'code' => 912_361]),
            'infection' => null,
            'occasion' => null,
            'secondaryTransport' => null,
            'assessment' => null,
        ];
        $indicationNormalized = IndicationNormalizedFactory::createOne(['name' => 'OverviewInsightsNorm']);

        $import = ImportFactory::createOne([
            'name' => 'OverviewInsightsImport',
            'hospital' => $hospital,
            'createdBy' => $user,
            'type' => ImportType::ALLOCATION,
            'status' => ImportStatus::COMPLETED,
            'exportStartsAt' => new \DateTimeImmutable('2026-02-01 00:00:00'),
            'exportEndsAt' => new \DateTimeImmutable('2026-07-01 00:00:00'),
        ]);

        $allocationDefaults = [
            ...$related,
            'import' => $import,
            'hospital' => $hospital,
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'gender' => AllocationGender::MALE,
            'urgency' => AllocationUrgency::EMERGENCY,
            'indicationNormalized' => $indicationNormalized,
            'isWithPhysician' => true,
        ];

        flush_after(static function () use ($allocationDefaults): void {
            AllocationFactory::createMany(340, $allocationDefaults + [
                'createdAt' => new \DateTimeImmutable('2026-02-15 09:00:00'),
                'arrivalAt' => new \DateTimeImmutable('2026-02-15 09:20:00'),
            ]);
            AllocationFactory::createMany(100, $allocationDefaults + [
                'createdAt' => new \DateTimeImmutable('2026-05-10 10:00:00'),
                'arrivalAt' => new \DateTimeImmutable('2026-05-10 10:20:00'),
            ]);
            AllocationFactory::createMany(130, $allocationDefaults + [
                'createdAt' => new \DateTimeImmutable('2026-06-10 11:00:00'),
                'arrivalAt' => new \DateTimeImmutable('2026-06-10 11:20:00'),
            ]);
        });

        $this->rebuildProjectionForImports([(int) $import->getId()]);
        $this->refreshOverviewMaterializedViews();
    }
}
