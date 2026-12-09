<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Functional\Controller;

use App\Allocation\Domain\Enum\AllocationUrgency;
use App\Allocation\Infrastructure\Factory\AllocationFactory;
use App\Allocation\Infrastructure\Factory\AssignmentFactory;
use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\IndicationNormalizedFactory;
use App\Allocation\Infrastructure\Factory\IndicationRawFactory;
use App\Allocation\Infrastructure\Factory\SpecialityFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Domain\Enum\ImportExportPeriodSource;
use App\Import\Domain\Enum\ImportStatus;
use App\Import\Domain\Enum\ImportType;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Shared\Application\DataTable\DataTablePreferenceService;
use App\Statistics\Application\Contract\ClosureVolumeProjectionRebuildInterface;
use App\Statistics\ClosureAnalytics\Infrastructure\Query\ClosureEventAllocationQuery;
use App\Statistics\ClosureAnalytics\UI\Twig\ClosureEventTableColumns;
use App\Tests\Statistics\Support\LoadsLazyFrames;
use App\Tests\Statistics\Support\RebuildsClosureAnalysis;
use App\Tests\Support\Security\InteractsWithAuthenticatedUser;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use App\User\Domain\Security\UserRole;
use Doctrine\Bundle\DoctrineBundle\DataCollector\DoctrineDataCollector;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

#[ResetDatabase]
final class ClosureAnalyticsControllerTest extends WebTestCase
{
    use ClockSensitiveTrait;
    use Factories;
    use InteractsWithAuthenticatedUser;
    use LoadsLazyFrames;
    use RebuildsClosureAnalysis;

    public function testEmptyDashboardUsesSharedStatisticsControls(): void
    {
        $client = self::createClient();
        $this->loginAsClosureBetaUser($client);
        $client->request(Request::METHOD_GET, '/statistics/closure-analytics?scope=public&period=all');

        $this->assertResponseIsSuccessful();
        $this->loadLazyFrames($client);
        $this->assertSelectorTextContains('[data-testid="stats-closure-heading"]', 'Closure analytics');
        $this->assertSelectorExists('[data-testid="stats-closure-kpis"]');
        $this->assertSelectorExists('[data-testid="stats-closure-no-hospital-access"]');
        $this->assertSelectorNotExists('[data-testid="stats-closure-empty"]');
        $this->assertSelectorNotExists('[data-testid="stats-closure-intervals"]');
        $this->assertSelectorExists('[data-testid="stats-closure-tabs"]');
        $this->assertSelectorExists('[data-testid="stats-closure-tab-overview"].active');
        $this->assertSelectorNotExists('[data-testid="stats-analysis-context-scope-group"]');
        $this->assertSelectorExists('[data-testid="stats-analysis-context-no-hospitals"]');
        $this->assertSelectorExists('[data-testid="stats-analysis-context-period"]');
        $this->assertSelectorExists('[data-testid="closure-filter-from"]');
        $this->assertSelectorExists('[data-testid="closure-filter-to"]');
        $this->assertSelectorExists('[data-testid="closure-filter-care-levels"]');
        $this->assertSelectorExists('[data-testid="closure-filter-reasons"]');
        $this->assertSelectorExists('[data-testid="closure-filter-event-types"]');
        $this->assertSelectorNotExists('[data-testid="closure-filter-hospitals"]');
        $this->assertSelectorExists('[data-testid="sidebar-entry-closures-overview"].active');
    }

    public function testClosureAnalyticsRequiresClosureBetaRoleAndIsHiddenFromNavigation(): void
    {
        $client = self::createClient();
        $this->loginAsRoleUser($client);

        $client->request(Request::METHOD_GET, '/statistics/closure-analytics?scope=public&period=all');
        $this->assertResponseStatusCodeSame(403);

        $client->request(Request::METHOD_GET, '/statistics/?scope=public&period=all');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('[data-testid="sidebar-statistics"]');
        $this->assertSelectorNotExists('[data-testid="sidebar-group-closures"]');
    }

    public function testDispatchAreaScopeIsNotSilentlyApplied(): void
    {
        $client = self::createClient();
        $this->loginAsClosureBetaUser($client);
        $client->request(Request::METHOD_GET, '/statistics/closure-analytics?scope=dispatch_area:99&period=all');

        $this->assertResponseIsSuccessful();
        $this->loadLazyFrames($client);
        $this->assertSelectorExists('[data-testid="stats-closure-no-hospital-access"]');
        self::assertStringNotContainsString('scope=public', (string) $client->getResponse()->headers->get('location'));
    }

    public function testPeriodStepNavigationIsAvailableOnAllClosurePages(): void
    {
        $client = self::createClient();
        $this->loginAsClosureBetaUser($client);

        foreach ([
            '/statistics/closure-analytics',
            '/statistics/closure-analytics/duration',
            '/statistics/closure-analytics/timeline',
            '/statistics/closure-analytics/events',
        ] as $path) {
            $client->request(
                Request::METHOD_GET,
                $path.'?scope=public&period=month&year=2026&month=5',
            );
            $this->assertResponseIsSuccessful();
            $this->assertSelectorExists('[data-testid="stats-period-navigation"]');
            $this->assertSelectorTextContains('[data-testid="stats-period-nav-previous"]', 'April 2026');
            $this->assertSelectorTextContains('[data-testid="stats-period-nav-next"]', 'June 2026');
            $previousUrl = $client->getCrawler()->filter('[data-testid="stats-period-nav-previous"] a')->attr('href');
            self::assertNotNull($previousUrl);
            self::assertStringStartsWith($path.'?', $previousUrl);
            self::assertStringContainsString('period=month', $previousUrl);
            self::assertStringContainsString('month=4', $previousUrl);
        }
    }

    public function testDetailsEndpointRendersTurboFrame(): void
    {
        $client = self::createClient();
        $this->loginAsClosureBetaUser($client);
        $client->request(Request::METHOD_GET, '/statistics/closure-analytics/details?scope=public&period=all');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('turbo-frame#stats-closure-details');
        $this->assertSelectorExists('[data-testid="stats-closure-intervals"]');
        $this->assertSelectorNotExists('[data-testid="stats-closure-breakdowns"]');
    }

    public function testRecurringProfilesTabHonorsPaginationAndSearch(): void
    {
        $client = self::createClient();
        $user = $this->loginAsClosureBetaUser($client);
        [$hospitalId] = $this->seedGroupedClosures($user);

        $client->request(
            Request::METHOD_GET,
            sprintf(
                '/statistics/closure-analytics/profiles?scope=hospital&hospital=%d&period=all&profilesPage=2&profilesLimit=25&profileQ=Functional&profilesSort=hospital&profilesOrder=asc',
                $hospitalId,
            ),
        );
        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('[data-testid="stats-closure-tab-profiles"].active');
        $this->assertSelectorExists('[data-testid="stats-closure-profiles-page"]');
        $searchValue = $client->getCrawler()->filter('[data-testid="closure-recurring-profile-search-input"]')->attr('value');
        self::assertSame('Functional', $searchValue);
    }

    public function testClosureTablesUseCardsWithTheirBreakpoints(): void
    {
        $client = self::createClient();
        $user = $this->loginAsClosureBetaUser($client);
        [$hospitalId] = $this->seedGroupedClosures($user);
        $scope = sprintf('scope=hospital&hospital=%d&period=all', $hospitalId);

        foreach (['events', 'intervals'] as $view) {
            $crawler = $client->request(Request::METHOD_GET, '/statistics/closure-analytics/details?'.$scope.'&tableView='.$view);
            $this->assertResponseIsSuccessful();
            $this->assertSelectorExists('[data-testid="data-table-cards"].data-table-cards--lg');
            self::assertCount(1, $crawler->filter('table.table tbody tr')->first()->filter('td.data-table-cell--primary'), $view.': the event is the card title.');
        }

        $client->request(Request::METHOD_GET, '/statistics/closure-analytics?'.$scope);
        $this->assertResponseIsSuccessful();
        $this->loadLazyFrames($client);
        $this->assertSelectorExists('[data-testid="stats-closure-units"] [data-testid="data-table-cards"].data-table-cards--lg');

        $crawler = $client->request(Request::METHOD_GET, '/statistics/closure-analytics/profiles?'.$scope);
        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('[data-testid="data-table-cards"].data-table-cards--lg');
        $row = $crawler->filter('table.table tbody tr')->first();
        self::assertSame(
            $row->filter('[data-testid="closure-recurring-profile-link"]')->attr('href'),
            $row->filter('.data-table-actions-menu [data-testid="closure-recurring-profile-menu-link"]')->attr('href'),
            'The card menu opens the same profile as the table button.',
        );
    }

    public function testRecurringProfilesRunTheGroupingQueryOnce(): void
    {
        $client = self::createClient();
        $user = $this->loginAsClosureBetaUser($client);
        [$hospitalId] = $this->seedGroupedClosures($user);

        $client->enableProfiler();
        $client->request(
            Request::METHOD_GET,
            sprintf('/statistics/closure-analytics/profiles?scope=hospital&hospital=%d&period=all', $hospitalId),
        );
        $this->assertResponseIsSuccessful();

        $profile = $client->getProfile();
        self::assertNotFalse($profile);
        $collector = $profile->getCollector('db');
        self::assertInstanceOf(DoctrineDataCollector::class, $collector);

        $groupingRuns = 0;
        foreach ($collector->getQueries() as $connectionQueries) {
            foreach ($connectionQueries as $query) {
                $sql = preg_replace('/\s+/', ' ', (string) $query['sql']) ?? '';
                if (str_contains($sql, 'g.profile_key, g.members, g.event_count FROM grouped g')) {
                    ++$groupingRuns;
                }
            }
        }

        // Rows and total of the paginated table come from the same result.
        self::assertSame(1, $groupingRuns);
    }

    public function testEventTablePaginatesAndPreservesAnalysisState(): void
    {
        $client = self::createClient();
        $user = $this->loginAsClosureBetaUser($client);
        [$hospitalId, , $departmentId, $specialityId] = $this->seedGroupedClosures($user);
        $connection = self::getContainer()->get(Connection::class);
        $importId = (int) $connection->fetchOne(
            'SELECT MIN(id) FROM import WHERE hospital_id = :hospital_id',
            ['hospital_id' => $hospitalId],
        );

        for ($day = 1; $day <= 30; ++$day) {
            $date = sprintf('2026-01-%02d', $day);
            $connection->insert('closure_interval', [
                'hospital_id' => $hospitalId,
                'import_id' => $importId,
                'speciality_id' => $specialityId,
                'department_id' => $departmentId,
                'starts_at' => $date.' 10:00:00',
                'ends_at' => $date.' 11:00:00',
                'care_level' => 'emergency',
                'reason' => 'technical_fault',
                'facility_kind' => 'clinic',
                'closure_unit' => 'Functional unit',
                'source_group_id' => null,
                'source_recorded_at' => $date.' 09:00:00',
                'source_changed_at' => $date.' 09:00:00',
            ]);
        }
        $this->rebuildClosureAnalysis();

        $client->request(
            Request::METHOD_GET,
            '/statistics/closure-analytics/details?scope=public&period=year&year=2026&sortBy=startsAt&orderBy=asc&limit=25&page=2&closureReasons[]=technical_fault',
        );

        $this->assertResponseIsSuccessful();
        $this->assertSelectorCount(5, '[data-testid="stats-closure-event-row"]');
        $this->assertSelectorTextContains('#result-count', 'Showing 26-30 of 30 results.');
        $this->assertSelectorTextNotContains('[data-testid="stats-closure-intervals"]', 'Ungrouped individual closure');
        $this->assertSelectorTextContains('[data-testid="stats-closure-intervals"]', 'Individual closure');
        $this->assertSelectorExists('[data-testid="stats-closure-intervals"] a.badge.bg-purple-lt');
        $previousUrl = $client->getCrawler()->filter('.pagination a')->first()->attr('href');
        self::assertNotNull($previousUrl);
        self::assertStringContainsString('period=year', $previousUrl);
        self::assertStringNotContainsString('scope=public', $previousUrl);
        self::assertStringContainsString('year=2026', $previousUrl);
        self::assertStringContainsString('sortBy=startsAt', $previousUrl);
        self::assertStringContainsString('orderBy=asc', $previousUrl);
        self::assertStringContainsString('closureReasons', $previousUrl);
    }

    public function testEventTableRestoresPerUserPreferencesAndAllowsUrlOverrides(): void
    {
        $client = self::createClient();
        $firstUser = $this->loginAsClosureBetaUser($client);
        $this->seedGroupedClosures($firstUser);
        $definition = self::getContainer()->get(ClosureEventTableColumns::class);
        self::getContainer()->get(DataTablePreferenceService::class)->save(
            $firstUser,
            ClosureEventTableColumns::PREFERENCE_KEY,
            [
                'visibleColumns' => ['reasons'],
                'columnOrder' => ['actualMinutes', 'reasons', 'startsAt', 'event'],
                'pageSize' => 50,
            ],
        );

        $client->request(Request::METHOD_GET, '/statistics/closure-analytics/details?scope=public&period=all');
        $this->assertResponseIsSuccessful();
        $headers = $client->getCrawler()->filter('[data-testid="stats-closure-intervals"] th')->each(
            static fn ($node): string => trim($node->text()),
        );
        self::assertSame(['Duration', 'Reason', 'Start', 'Event'], array_slice($headers, 0, 4));
        $this->assertSelectorTextContains('[data-testid="stats-closure-intervals"]', '50 records');

        $client->request(
            Request::METHOD_GET,
            '/statistics/closure-analytics/details?scope=public&period=all&columns=hospital&columnOrder=hospital%2CstartsAt%2Cevent%2CactualMinutes&limit=100',
        );
        $this->assertResponseIsSuccessful();
        $overrideHeaders = $client->getCrawler()->filter('[data-testid="stats-closure-intervals"] th')->each(
            static fn ($node): string => trim($node->text()),
        );
        self::assertSame(['Hospital', 'Start', 'Event', 'Duration'], array_slice($overrideHeaders, 0, 4));
        $this->assertSelectorTextContains('[data-testid="stats-closure-intervals"]', '100 records');

        $secondUser = UserFactory::createOne([
            'roles' => [UserRole::USER, UserRole::PARTICIPANT],
        ]);
        $client->loginUser($secondUser);
        $client->request(Request::METHOD_GET, '/statistics/closure-analytics/details?scope=public&period=all');
        $this->assertResponseIsSuccessful();
        $secondHeaders = $client->getCrawler()->filter('[data-testid="stats-closure-intervals"] th')->each(
            static fn ($node): string => trim($node->text()),
        );
        self::assertSame(['Start', 'End', 'Hospital', 'Event'], array_slice($secondHeaders, 0, 4));
        $this->assertSelectorTextContains('[data-testid="stats-closure-intervals"]', '25 records');
        self::assertSame(
            $definition->preferenceSchema()->defaults()->toArray(),
            self::getContainer()->get(DataTablePreferenceService::class)
                ->resolve($secondUser, $definition->preferenceSchema())
                ->toArray(),
        );
    }

    /**
     * The overview renders the volume burden as a lazy frame; the frame endpoint fills in the deviation and share KPIs.
     */
    public function testOverviewLazyLoadsTheVolumeBurdenFrame(): void
    {
        $client = self::createClient();
        $user = $this->loginAsClosureBetaUser($client);
        $this->seedGroupedClosures($user);

        $client->request(Request::METHOD_GET, '/statistics/closure-analytics?scope=public&period=all');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('[data-testid="stats-closure-kpis"]', 'Actual closure time');
        $this->assertSelectorCount(3, '[data-testid="stats-closure-kpis"] .card');
        $this->assertSelectorExists('turbo-frame#stats-closure-volume-burden[src*="/statistics/closure-analytics/volume-burden?"][loading="lazy"]');
        $this->assertSelectorExists('turbo-frame#stats-closure-volume-burden [data-testid="stats-closure-volume-burden-placeholder"][aria-busy="true"]');
        $this->assertSelectorNotExists('[data-testid="stats-closure-kpi-deviation"]');
        $this->assertSelectorTextContains('[data-testid="stats-closure-volume-burden-placeholder"]', 'Deviation of observed and expected assignments');
        $this->assertSelectorTextContains('[data-testid="stats-closure-volume-burden-placeholder"]', 'Share of expected hospital volume');
        $this->assertSelectorNotExists('[data-testid="stats-closure-volume"]');
        $this->assertSelectorNotExists('[data-testid="stats-closure-coverage"]');
        $this->assertSelectorTextNotContains('[data-testid="stats-closure-kpis"]', 'Intervals');
        $this->assertSelectorNotExists('[data-testid="stats-closure-duration-load"]');
        $this->assertSelectorExists('[data-testid="stats-closure-tab-duration"]');

        $client->request(Request::METHOD_GET, '/statistics/closure-analytics/volume-burden?scope=public&period=all');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('turbo-frame#stats-closure-volume-burden');
        $this->assertSelectorTextContains('[data-testid="stats-closure-kpi-deviation"]', 'Deviation of observed and expected assignments');
        $this->assertSelectorTextContains('[data-testid="stats-closure-kpi-share"]', 'Share of expected hospital volume');
        $this->assertSelectorNotExists('[data-testid="stats-closure-volume-burden-placeholder"]');
    }

    /**
     * The duration tab shows the median duration, the shares, the breakdowns and the pauses of the seeded closures.
     */
    public function testDurationTabSummarisesDurationsAndPauses(): void
    {
        $client = self::createClient();
        $user = $this->loginAsClosureBetaUser($client);
        $this->seedGroupedClosures($user);

        $client->request(Request::METHOD_GET, '/statistics/closure-analytics/duration?scope=public&period=all');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('[data-testid="stats-closure-tab-duration"].active');
        $this->assertSelectorTextContains('[data-testid="stats-closure-tab-duration"]', 'Duration and time burden');
        $this->assertSelectorTextContains('[data-testid="stats-closure-duration-median"]', 'Median duration');
        $this->assertSelectorTextContains('[data-testid="stats-closure-duration-median"]', '2 h');
        $this->assertSelectorTextNotContains('[data-testid="stats-closure-duration-median"]', 'Typical duration of an event');
        $this->assertSelectorNotExists('[data-testid="stats-closure-duration-clipping"]');
        $this->assertSelectorTextContains('[data-testid="stats-closure-duration-shares"]', 'No department closed');
        $this->assertSelectorExists('[data-testid="stats-closure-duration-shares"][data-controller="chart-download"] [data-testid="chart-card-download"]');
        $this->assertSelectorExists('[data-testid="stats-closure-duration-specialities"][data-controller="chart-download"] [data-testid="chart-card-download"]');
        $this->assertSelectorTextNotContains('[data-testid="stats-closure-duration-shares"]', 'At least one department closed');
        $this->assertSelectorTextContains('[data-testid="stats-closure-duration-specialities"]', 'Functional Closure Speciality A');
        $this->assertSelectorTextNotContains('[data-testid="stats-closure-duration-specialities"]', 'Functional Closure Speciality A (1)');
        $this->assertSelectorTextContains('[data-testid="stats-closure-duration-specialities"]', 'Specialities by number of closures');
        $this->assertSelectorTextContains('[data-testid="stats-closure-duration-reasons"]', 'No bed capacity');
        $this->assertSelectorTextNotContains('[data-testid="stats-closure-duration-reasons"]', 'No bed capacity (1)');
        $this->assertSelectorTextNotContains('[data-testid="stats-closure-duration-reasons"]', 'Reasons by number of closures');
        $this->assertSelectorTextNotContains('[data-testid="stats-closure-duration-reasons"]', 'must not be added together');
        $this->assertSelectorTextNotContains('[data-testid="stats-closure-duration-specialities"]', 'individual values instead of a box');
        $this->assertSelectorTextContains('[data-testid="stats-closure-duration-pauses"]', 'Median gap without a closure');
        $this->assertSelectorTextNotContains('[data-testid="stats-closure-duration-pauses"]', 'Not computable');
        $this->assertSelectorTextContains('[data-testid="stats-closure-duration-pauses"]', 'Per 24 h without a closure');
        $this->assertSelectorTextContains('[data-testid="stats-closure-duration-pauses"]', 'Per 24 h with at least one closure');
    }

    /**
     * Breakdowns, unit table and chart months of the overview: three closures of one source group plus one closure in the previous month.
     */
    public function testOverviewShowsBreakdownsUnitsAndTheRollingChart(): void
    {
        $client = self::createClient();
        $user = $this->loginAsClosureBetaUser($client);
        $this->seedGroupedClosures($user);

        $client->request(Request::METHOD_GET, '/statistics/closure-analytics?scope=public&period=all');
        $this->assertResponseIsSuccessful();
        $this->loadLazyFrames($client);
        $this->assertSelectorExists('.col-xl-8 [data-closure-analytics-charts-target="timeSeriesChart"]');
        $this->assertSelectorExists('.col-xl-8 [data-closure-analytics-charts-target="heatmapChart"]');
        // #2356: both charts have a PNG download on their card.
        $this->assertSelectorExists('[data-controller="chart-download"] [data-closure-analytics-charts-target="timeSeriesChart"]');
        $this->assertSelectorExists('[data-controller="chart-download"] [data-closure-analytics-charts-target="heatmapChart"]');
        self::assertCount(2, $client->getCrawler()->filter('.col-xl-8 [data-testid="chart-card-download"]'));
        $this->assertSelectorTextNotContains('body', 'not a percentage');
        $this->assertSelectorExists('[data-closure-analytics-charts-target="timeSeriesChart"]');
        $this->assertSelectorExists('[data-closure-analytics-charts-target="heatmapChart"]');
        $this->assertSelectorTextContains('[data-testid="stats-closure-breakdown-event_type"]', 'Event types');
        $this->assertSelectorTextContains('[data-testid="stats-closure-breakdown-event_type"]', 'Source group');
        $this->assertSelectorTextContains('[data-testid="stats-closure-breakdown-event_type"]', '100.0%');
        $this->assertSelectorTextContains('[data-testid="stats-closure-breakdown-event_type"]', '2 events · 4 h');
        $this->assertSelectorTextContains('[data-testid="stats-closure-breakdown-event_type"]', 'Cluster');
        $this->assertSelectorTextContains('[data-testid="stats-closure-breakdown-event_type"]', 'Individual closure');
        $this->assertSelectorTextContains('[data-testid="stats-closure-breakdown-event_type"]', '0 events');
        $this->assertSelectorTextContains('[data-testid="stats-closure-breakdown-reason"]', 'No bed capacity');
        $this->assertSelectorTextContains('[data-testid="stats-closure-breakdown-reason"]', '100.0%');
        $this->assertSelectorTextContains('[data-testid="stats-closure-breakdown-reason"]', '4 closures · 4 h');
        $this->assertSelectorTextContains('[data-testid="stats-closure-breakdown-care_level"]', 'SK1');
        $this->assertSelectorTextContains('[data-testid="stats-closure-breakdown-care_level"]', '25.0%');
        $this->assertSelectorTextContains('[data-testid="stats-closure-breakdown-care_level"]', '75.0%');
        $this->assertSelectorTextContains('[data-testid="stats-closure-breakdown-care_level"]', '1 closure · 2 h');
        $this->assertSelectorNotExists('[data-testid^="stats-closure-breakdown-"] .card-footer');
        $this->assertSelectorTextContains('[data-testid="stats-closure-breakdowns"]', 'Functional Closure Hospital');
        $this->assertSelectorTextContains('[data-testid="stats-closure-breakdowns"]', 'Functional Closure Department A');
        $this->assertSelectorExists('[data-testid="stats-closure-units"] table');
        $this->assertSelectorTextContains('[data-testid="stats-closure-units"]', 'Hospital');
        $this->assertSelectorTextContains('[data-testid="stats-closure-units"]', 'Name');
        $this->assertSelectorTextContains('[data-testid="stats-closure-units"]', 'Share');
        $this->assertSelectorTextContains('[data-testid="stats-closure-units"]', 'Number of events');
        $this->assertSelectorTextContains('[data-testid="stats-closure-units"]', 'Duration');
        $this->assertSelectorTextContains('[data-testid="stats-closure-units"]', '25 records');
        $this->assertSelectorTextContains('[data-testid="stats-closure-unit-name"]', 'Functional unit');
        $this->assertSelectorTextNotContains('[data-testid="stats-closure-unit-name"]', 'Functional Closure Hospital');
        $this->assertSelectorExists('[data-testid="stats-closure-units"] a[href*="unitsSort=hospital"]');
        $this->assertSelectorExists('[data-testid="stats-closure-units"] .card-footer');
        $this->assertSelectorExists('[data-testid="stats-closure-units"] [data-testid="data-table-columns"]');
        $this->assertSelectorExists('[data-testid="stats-closure-units"] [data-testid="data-table-sort"]');
        $this->assertSelectorExists('[data-testid="stats-closure-units"] form[data-controller="data-table-columns"]');
        $this->assertSelectorExists('[data-testid="stats-closure-units"] [data-testid="data-table-sort-form"][method="post"]');
        $this->assertSelectorExists('[data-testid="stats-closure-units"] [data-testid="data-table-sort-form"] select[name="sortBy"]');
        $this->assertSelectorExists('[data-testid="stats-closure-units"] [data-testid="data-table-sort-form"] select[name="orderBy"]');
        $this->assertSelectorExists('[data-testid="stats-closure-units"] [data-testid="data-table-sort-form"] select[name="pageSize"]');
        $this->assertSelectorExists('[data-testid="stats-closure-units"] th[aria-sort="descending"]');
        $this->assertSelectorExists('[data-testid="closure-filter-units"]');
        $this->assertSelectorNotExists('[data-testid="closure-filter-hospitals"]');
        $this->assertSelectorExists('[data-testid="stats-closure-unit-profile-link"]');
        $this->assertSelectorNotExists('turbo-frame#stats-closure-timeline');
        $this->assertSelectorNotExists('turbo-frame#stats-closure-details');
        $this->assertSelectorExists('[data-testid="stats-closure-tab-overview"].active');
        $this->assertSelectorExists('[data-testid="statistics-filters-drawer-trigger"]');
        self::assertStringContainsString('closedHours', $client->getCrawler()->html());
        self::assertStringNotContainsString('closedShares', $client->getCrawler()->html());

        $client->request(Request::METHOD_GET, '/statistics/closure-analytics?scope=public&period=last_12_months');
        $this->assertResponseIsSuccessful();
        $rollingChart = $this->loadLazyFrames($client)->html();
        $currentMonth = $this->currentMonthStart();
        self::assertStringContainsString($currentMonth->modify('-11 months')->format('Y-m'), $rollingChart);
        self::assertStringContainsString($currentMonth->format('Y-m'), $rollingChart);

        $client->request(
            Request::METHOD_GET,
            '/statistics/closure-analytics?scope=public&period=last_12_months&unitsColumns=name&unitsColumnOrder=name',
        );
        $this->assertResponseIsSuccessful();
        $this->loadLazyFrames($client);
        $unitHeaders = $client->getCrawler()->filter('[data-testid="stats-closure-units"] th')->each(
            static fn ($node): string => trim($node->text()),
        );
        self::assertSame(['Name'], $unitHeaders);
    }

    /**
     * Unit options and unit profile links carry the hospital id and the scope, for one hospital and for "my hospitals".
     */
    public function testUnitFilterAndProfileLinksFollowTheScope(): void
    {
        $client = self::createClient();
        $user = $this->loginAsClosureBetaUser($client);
        [$hospitalId, , , $specialityId] = $this->seedGroupedClosures($user);

        $hospitalScopeQuery = sprintf(
            'scope=hospital&hospital=%d&period=all',
            $hospitalId,
        );
        $client->request(
            Request::METHOD_GET,
            '/statistics/closure-analytics?'.$hospitalScopeQuery,
        );
        $this->assertResponseIsSuccessful();
        $this->loadLazyFrames($client);
        $this->assertSelectorExists('[data-testid="closure-filter-units"]');
        $this->assertSelectorNotExists('[data-testid="closure-filter-hospitals"]');
        $this->assertSelectorExists('[data-testid="closure-filter-units"] option[value="Functional unit"]');
        $this->assertSelectorExists('[data-testid="stats-closure-unit-profile-link"]');
        $unitProfileUrl = $client->getCrawler()->filter('[data-testid="stats-closure-unit-profile-link"]')->attr('href');
        self::assertNotNull($unitProfileUrl);
        self::assertStringContainsString('/statistics/closure-analytics/profiles/unit/'.$hospitalId, $unitProfileUrl);
        parse_str((string) parse_url($unitProfileUrl, PHP_URL_QUERY), $unitProfileQuery);
        self::assertSame('Functional unit', $unitProfileQuery['unit'] ?? null);
        self::assertSame('hospital', $unitProfileQuery['scope'] ?? null);
        self::assertSame((string) $hospitalId, $unitProfileQuery['hospital'] ?? null);

        $client->request(Request::METHOD_GET, $unitProfileUrl);
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('[data-testid="closure-profile-title"]', 'Functional unit');
        $unitTimelineUrl = $client->getCrawler()->filter('[data-testid="closure-profile-timeline-link"]')->attr('href');
        self::assertNotNull($unitTimelineUrl);
        $client->request(Request::METHOD_GET, $unitTimelineUrl);
        $this->assertResponseIsSuccessful();
        $timelineSource = $client->getCrawler()->filter('turbo-frame#stats-closure-timeline')->attr('src');
        self::assertNotNull($timelineSource);
        self::assertStringContainsString('closureProfile', $timelineSource);

        $client->request(
            Request::METHOD_GET,
            '/statistics/closure-analytics?'.$hospitalScopeQuery.'&closureUnits[]=Functional%20unit',
        );
        $this->assertResponseIsSuccessful();
        $this->loadLazyFrames($client);
        $this->assertSelectorExists('[data-testid="closure-filter-units"] option[value="Functional unit"][selected]');
        $this->assertSelectorTextContains('[data-testid="statistics-filters-active"]', 'Functional unit');

        $secondHospitalId = $this->seedSecondHospital($user, $specialityId);

        $client->request(
            Request::METHOD_GET,
            '/statistics/closure-analytics?scope=my_hospitals&period=all',
        );
        $this->assertResponseIsSuccessful();
        $this->loadLazyFrames($client);
        $myHospitalsUnitValue = $hospitalId.':Functional unit';
        $this->assertSelectorExists(sprintf(
            '[data-testid="closure-filter-units"] option[value="%s"]',
            $myHospitalsUnitValue,
        ));
        $myHospitalsUnitUrl = $client->getCrawler()->filter('[data-testid="stats-closure-unit-profile-link"]')->attr('href');
        self::assertNotNull($myHospitalsUnitUrl);
        self::assertStringContainsString('/statistics/closure-analytics/profiles/unit/'.$hospitalId, $myHospitalsUnitUrl);
        parse_str((string) parse_url($myHospitalsUnitUrl, PHP_URL_QUERY), $myHospitalsUnitQuery);
        self::assertSame('Functional unit', $myHospitalsUnitQuery['unit'] ?? null);
        self::assertSame('my_hospitals', $myHospitalsUnitQuery['scope'] ?? null);
    }

    /**
     * Closure filters stay selected, reach every tab and frame, count in the drawer badge and are dropped by the reset link.
     */
    public function testClosureFiltersCarryIntoTabsAndReset(): void
    {
        $client = self::createClient();
        $user = $this->loginAsClosureBetaUser($client);
        [$hospitalId, , $departmentId, $specialityId] = $this->seedGroupedClosures($user);

        $secondHospitalId = $this->seedSecondHospital($user, $specialityId);

        $filterQuery = $this->closureFilterQuery($departmentId, $specialityId);

        $client->request(
            Request::METHOD_GET,
            '/statistics/closure-analytics?scope=public&period=all&'.$filterQuery,
        );
        $this->assertResponseIsSuccessful();
        $this->loadLazyFrames($client);
        $this->assertSelectorExists(sprintf('[data-testid="closure-filter-departments"] option[value="%d"][selected]', $departmentId));
        $this->assertSelectorExists(sprintf('[data-testid="closure-filter-specialities"] option[value="%d"][selected]', $specialityId));
        $this->assertSelectorExists('[data-testid="closure-filter-care-levels"] option[value="emergency"][selected]');
        $this->assertSelectorExists('[data-testid="closure-filter-reasons"] option[value="no_bed_capacity"][selected]');
        self::assertSame('', (string) $client->getCrawler()->filter('[data-testid="closure-filter-from"]')->attr('value'));
        self::assertSame('', (string) $client->getCrawler()->filter('[data-testid="closure-filter-to"]')->attr('value'));
        $this->assertSelectorExists('[data-testid="closure-filter-hospitals"]');
        $this->assertSelectorExists(sprintf('[data-testid="closure-filter-hospitals"] option[value="%d"]', $hospitalId));
        $this->assertSelectorExists(sprintf('[data-testid="closure-filter-hospitals"] option[value="%d"]', $secondHospitalId));
        $this->assertSelectorTextContains('[data-testid="statistics-filters-active"]', 'Functional Closure Department A');
        $this->assertSelectorTextContains('[data-testid="statistics-filters-active"]', 'Functional Closure Speciality A');
        $this->assertSelectorTextContains('[data-testid="statistics-filters-active"]', 'SK1');
        $this->assertSelectorTextContains('[data-testid="statistics-filters-active"]', 'No bed capacity');
        $this->assertSelectorTextSame('[data-testid="statistics-filters-drawer-trigger"] .badge', '4');
        $resetUrl = $client->getCrawler()->filter('[data-testid="statistics-filters-clear"]')->attr('href');
        self::assertNotNull($resetUrl);
        self::assertStringNotContainsString('scope=public', $resetUrl);
        self::assertStringContainsString('period=all', $resetUrl);
        self::assertStringNotContainsString('closureDepartments', $resetUrl);
        self::assertStringNotContainsString('closureSpecialities', $resetUrl);
        self::assertStringNotContainsString('closureCareLevels', $resetUrl);
        self::assertStringNotContainsString('closureReasons', $resetUrl);
        self::assertStringNotContainsString('closureUnits', $resetUrl);
        self::assertStringNotContainsString('closureFrom', $resetUrl);
        self::assertStringNotContainsString('closureTo', $resetUrl);
        self::assertStringNotContainsString('closureEventTypes', $resetUrl);
        self::assertStringNotContainsString('closureHospitals', $resetUrl);
        $this->assertSelectorTextNotContains('[data-testid="statistics-filters-active"]', 'Functional Closure Hospital B');
        $timelineTabUrl = $client->getCrawler()->filter('[data-testid="stats-closure-tab-timeline"]')->attr('href');
        self::assertNotNull($timelineTabUrl);
        self::assertStringContainsString('closureDepartments', $timelineTabUrl);
        self::assertStringContainsString('closureSpecialities', $timelineTabUrl);
        self::assertStringContainsString('closureCareLevels', $timelineTabUrl);
        self::assertStringContainsString('closureReasons', $timelineTabUrl);

        $client->request(
            Request::METHOD_GET,
            '/statistics/closure-analytics/timeline?scope=public&period=all&'.$filterQuery,
        );
        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('[data-testid="stats-closure-tab-timeline"].active');
        $this->assertSelectorExists('[data-testid="stats-closure-timeline-page"]');
        $timelineSource = $client->getCrawler()->filter('turbo-frame#stats-closure-timeline')->attr('src');
        self::assertNotNull($timelineSource);
        self::assertStringContainsString('/statistics/closure-analytics/timeline/frame', $timelineSource);
        self::assertStringContainsString('closureDepartments', $timelineSource);
        self::assertStringContainsString('closureSpecialities', $timelineSource);
        self::assertStringContainsString('closureCareLevels', $timelineSource);
        self::assertStringContainsString('closureReasons', $timelineSource);

        $client->request(
            Request::METHOD_GET,
            '/statistics/closure-analytics/duration?scope=public&period=all&'.$filterQuery,
        );
        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('[data-testid="stats-closure-tab-duration"].active');
        $this->assertSelectorTextContains('[data-testid="stats-closure-duration-median"]', 'Median duration');
        $this->assertSelectorTextContains('[data-testid="stats-closure-duration-pauses"]', 'Median gap without a closure');
        $this->assertSelectorExists('[data-testid="stats-closure-duration-pauses"] .datagrid');

        $client->request(
            Request::METHOD_GET,
            '/statistics/closure-analytics/events?scope=public&period=all&'.$filterQuery,
        );
        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('[data-testid="stats-closure-tab-events"].active');
        $this->assertSelectorExists('[data-testid="stats-closure-events-page"]');
        $detailsSource = $client->getCrawler()->filter('turbo-frame#stats-closure-details')->attr('src');
        self::assertNotNull($detailsSource);
        self::assertStringContainsString('closureDepartments', $detailsSource);
        self::assertStringContainsString('closureSpecialities', $detailsSource);
        self::assertStringContainsString('closureCareLevels', $detailsSource);
        self::assertStringContainsString('closureReasons', $detailsSource);

        $client->request(
            Request::METHOD_GET,
            '/statistics/closure-analytics?scope=public&period=all&'.$filterQuery.'&closureFrom=2026-03-01&closureTo=2026-03-15&closureEventTypes[]=source_group',
        );
        $this->assertResponseIsSuccessful();
        $this->loadLazyFrames($client);
        $this->assertSelectorExists('[data-testid="closure-filter-from"][value="2026-03-01"]');
        $this->assertSelectorExists('[data-testid="closure-filter-to"][value="2026-03-15"]');
        $this->assertSelectorExists('[data-testid="closure-filter-event-types"] option[value="source_group"][selected]');
        $this->assertSelectorExists('[data-testid="closure-filter-event-types"] option[value="cluster"]');
        $this->assertSelectorExists('[data-testid="closure-filter-event-types"] option[value="single"]');
        $this->assertSelectorTextContains('[data-testid="statistics-filters-active"]', '2026-03-01 – 2026-03-15');
        $this->assertSelectorTextContains('[data-testid="statistics-filters-active"]', 'Source group');
        $this->assertSelectorTextSame('[data-testid="statistics-filters-drawer-trigger"] .badge', '6');
        $extendedResetUrl = $client->getCrawler()->filter('[data-testid="statistics-filters-clear"]')->attr('href');
        self::assertNotNull($extendedResetUrl);
        self::assertStringNotContainsString('closureFrom', $extendedResetUrl);
        self::assertStringNotContainsString('closureEventTypes', $extendedResetUrl);

        $client->request(
            Request::METHOD_GET,
            '/statistics/closure-analytics?scope=public&period=all&'.$filterQuery.'&closureHospitals[]='.$hospitalId,
        );
        $this->assertResponseIsSuccessful();
        $this->loadLazyFrames($client);
        parse_str((string) parse_url((string) $client->getRequest()->getUri(), PHP_URL_QUERY), $narrowedHospitalQuery);
        self::assertSame('hospital', $narrowedHospitalQuery['scope'] ?? null);
        self::assertSame((string) $hospitalId, $narrowedHospitalQuery['hospital'] ?? null);
        self::assertArrayNotHasKey('closureHospitals', $narrowedHospitalQuery);
        $this->assertSelectorExists(sprintf(
            '[data-testid="stats-analysis-context-hospitals"] option[value="hospital:%d"][selected]',
            $hospitalId,
        ));
        $this->assertSelectorNotExists(sprintf(
            '[data-testid="stats-analysis-context-hospitals"] option[value="hospital:%d"][selected]',
            $secondHospitalId,
        ));
        $this->assertSelectorNotExists('[data-testid="closure-filter-hospitals"]');
        $this->assertSelectorTextContains('[data-testid="stats-closure-breakdowns"]', 'Functional Closure Hospital');
        $this->assertSelectorTextNotContains('[data-testid="stats-closure-breakdowns"]', 'Functional Closure Hospital B');
        $this->assertSelectorTextSame('[data-testid="statistics-filters-drawer-trigger"] .badge', '4');
        $hospitalResetUrl = $client->getCrawler()->filter('[data-testid="statistics-filters-clear"]')->attr('href');
        self::assertNotNull($hospitalResetUrl);
        self::assertStringNotContainsString('closureHospitals', $hospitalResetUrl);
    }

    /**
     * The timeline frame labels each period, drills down from year to event and keeps the filters in its links.
     */
    public function testTimelineFrameBreadcrumbsAndGrains(): void
    {
        $client = self::createClient();
        $user = $this->loginAsClosureBetaUser($client);
        [, , $departmentId, $specialityId] = $this->seedGroupedClosures($user);

        $filterQuery = $this->closureFilterQuery($departmentId, $specialityId);

        foreach ([
            ['month', '2026&month=5', '05/2026'],
            ['quarter', '2026&quarter=2', 'Q2 2026'],
            ['year', '2026', '2026'],
        ] as [$period, $periodQuery, $expectedLabel]) {
            $client->request(Request::METHOD_GET, sprintf(
                '/statistics/closure-analytics/timeline/frame?scope=public&period=%s&year=%s',
                $period,
                $periodQuery,
            ));
            $this->assertResponseIsSuccessful();
            $this->assertSelectorCount(1, '[data-testid="closure-timeline-breadcrumb"] .breadcrumb-item');
            $this->assertSelectorTextSame(
                '[data-testid="closure-timeline-breadcrumb"] .breadcrumb-item.active',
                $expectedLabel,
            );
        }
        $client->request(
            Request::METHOD_GET,
            '/statistics/closure-analytics/timeline/frame?scope=public&period=month&year=2026&month=5&timeline_grain=year',
        );
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextSame(
            '[data-testid="closure-timeline-breadcrumb"] .breadcrumb-item.active',
            '05/2026',
        );

        $client->request(Request::METHOD_GET, '/statistics/closure-analytics/timeline/frame?scope=public&period=all&timeline_grain=year');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('turbo-frame#stats-closure-timeline', '2026');
        $this->assertSelectorExists('.closure-timeline-scroll--years');
        $this->assertSelectorExists('[data-testid="closure-timeline-grid"]');
        $this->assertSelectorExists('.closure-timeline-cell--closed');
        $this->assertSelectorExists('a[data-turbo-frame="stats-closure-timeline"]');
        $this->assertSelectorTextContains('.closure-timeline-legend', 'No closure represented');

        $client->request(
            Request::METHOD_GET,
            '/statistics/closure-analytics/timeline/frame?scope=public&period=last_12_months',
        );
        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('[data-testid="closure-timeline-grid"]');
        $this->assertSelectorNotExists('.closure-timeline-scroll--years');
        $this->assertSelectorCount(1, '[data-testid="closure-timeline-breadcrumb"] .breadcrumb-item');

        $client->request(
            Request::METHOD_GET,
            '/statistics/closure-analytics/timeline/frame?scope=public&period=last_12_months&timeline_grain=month&timeline_from='.$this->currentMonthStart()->format('Y-m-d'),
        );
        $this->assertResponseIsSuccessful();
        $this->assertSelectorNotExists('.closure-timeline-cell--closed');
        $this->assertSelectorTextContains('turbo-frame#stats-closure-timeline', 'No closure intervals');

        // A relative timeline_from would read the wall clock; it is ignored like a missing one (#2181).
        $client->request(Request::METHOD_GET, '/statistics/closure-analytics/timeline/frame?scope=public&period=all&timeline_grain=month&timeline_from=today');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('.closure-timeline-cell--closed');

        foreach (['quarter', 'month', 'week', 'day', 'event'] as $grain) {
            $client->request(Request::METHOD_GET, sprintf(
                '/statistics/closure-analytics/timeline/frame?scope=public&period=all&timeline_grain=%s&timeline_from=2026-05-01',
                $grain,
            ));
            $this->assertResponseIsSuccessful();
            $this->assertSelectorExists('turbo-frame#stats-closure-timeline');
        }
        $this->assertSelectorExists('[data-testid="closure-timeline-segments"]');
        $this->assertSelectorExists('.closure-timeline-segment--source_group');
        $this->assertSelectorTextContains('.closure-timeline-legend', 'Source group');
        $this->assertSelectorTextContains('.closure-timeline-legend', 'Cluster');
        $this->assertSelectorTextContains('.closure-timeline-legend', 'Individual closure');
        $this->assertSelectorCount(6, '[data-testid="closure-timeline-breadcrumb"] .breadcrumb-item');
        $this->assertSelectorTextSame('[data-testid="closure-timeline-breadcrumb"] .breadcrumb-item.active', 'Events');
        $this->assertSelectorCount(2, '.closure-timeline-department');
        $this->assertSelectorTextContains('.closure-timeline-department__label', 'Functional Closure Department A');
        $this->assertSelectorExists('.closure-timeline-department + .closure-timeline-lane + .closure-timeline-lane');
        $this->assertSelectorTextContains('[data-testid="closure-timeline-segments"]', 'SK1');
        $this->assertSelectorTextContains('[data-testid="closure-timeline-segments"]', 'SK2');

        $client->request(
            Request::METHOD_GET,
            '/statistics/closure-analytics/timeline/frame?scope=public&period=all&timeline_grain=week&timeline_from=2026-04-27',
        );
        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('[data-testid="closure-timeline-period-departments"]');
        $this->assertSelectorCount(7, '.closure-timeline-week-day');
        $this->assertSelectorCount(2, '[data-testid="closure-timeline-period-departments"] .closure-timeline-department');
        $this->assertSelectorCount(3, '.closure-timeline-week-lane');
        $this->assertSelectorCount(3, '.closure-timeline-week-lane .closure-timeline-segment');
        $this->assertSelectorExists('.closure-timeline-week-lane .closure-timeline-segment--source_group');
        $this->assertSelectorTextContains('.closure-timeline-legend', 'Source group');
        $this->assertSelectorTextContains(
            '[data-testid="closure-timeline-period-departments"]',
            'Functional Closure Department A',
        );
        $this->assertSelectorTextContains('[data-testid="closure-timeline-period-departments"]', 'SK1');
        $this->assertSelectorTextContains('[data-testid="closure-timeline-period-departments"]', 'SK2');
        $this->assertSelectorTextNotContains('[data-testid="closure-timeline-period-departments"]', 'functional-group');
        $dayJumpUrl = $client->getCrawler()->filter('.closure-timeline-week-day')->first()->attr('href');
        self::assertNotNull($dayJumpUrl);
        self::assertStringContainsString('timeline_grain=day', $dayJumpUrl);

        $client->request(
            Request::METHOD_GET,
            '/statistics/closure-analytics/timeline/frame?scope=public&period=all&timeline_grain=month&timeline_from=2026-05-01',
        );
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains(
            '[data-testid="closure-timeline-period-departments"]',
            'Departments and urgency levels over the month',
        );
        $this->assertSelectorCount(31, '.closure-timeline-week-day');
        $this->assertSelectorCount(3, '.closure-timeline-week-lane');

        $client->request(
            Request::METHOD_GET,
            '/statistics/closure-analytics/timeline/frame?scope=public&period=all&timeline_grain=quarter&timeline_from=2026-04-01',
        );
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains(
            '[data-testid="closure-timeline-period-departments"]',
            'Departments and urgency levels over the quarter',
        );
        self::assertGreaterThanOrEqual(13, $client->getCrawler()->filter('.closure-timeline-week-day')->count());
        $this->assertSelectorCount(3, '.closure-timeline-week-lane');
        $weekJumpUrl = null;
        foreach ($client->getCrawler()->filter('.closure-timeline-week-day')->each(
            static fn ($node): array => ['label' => trim($node->text()), 'url' => $node->attr('href')],
        ) as $weekLink) {
            if ('KW 18' === $weekLink['label']) {
                $weekJumpUrl = $weekLink['url'];
                break;
            }
        }
        self::assertNotNull($weekJumpUrl);
        self::assertStringContainsString('timeline_grain=week', $weekJumpUrl);
        self::assertStringContainsString('timeline_from=2026-04-27', $weekJumpUrl);

        $client->request(
            Request::METHOD_GET,
            '/statistics/closure-analytics/timeline/frame?scope=public&period=all&timeline_grain=day&timeline_from=2026-05-01&'.$filterQuery,
        );
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.closure-timeline-department__label', 'Functional Closure Department A');
        $this->assertSelectorTextNotContains('[data-testid="closure-timeline-segments"]', 'Functional Closure Department B');
        $segmentUrl = $client->getCrawler()->filter('.closure-timeline-segment')->attr('href');
        self::assertNotNull($segmentUrl);
        self::assertStringContainsString('/statistics/closure-analytics/events/', $segmentUrl);
        self::assertStringContainsString('closureDepartments', $segmentUrl);
        self::assertStringContainsString('closureSpecialities', $segmentUrl);
        self::assertStringContainsString('closureCareLevels', $segmentUrl);
        self::assertStringContainsString('closureReasons', $segmentUrl);
        $breadcrumbUrls = $client->getCrawler()
            ->filter('[data-testid="closure-timeline-breadcrumb"] a')
            ->each(static fn ($node): ?string => $node->attr('href'));
        self::assertCount(4, $breadcrumbUrls);
        foreach ($breadcrumbUrls as $breadcrumbUrl) {
            self::assertNotNull($breadcrumbUrl);
            self::assertStringContainsString('closureDepartments', $breadcrumbUrl);
            self::assertStringContainsString('closureSpecialities', $breadcrumbUrl);
            self::assertStringContainsString('closureCareLevels', $breadcrumbUrl);
            self::assertStringContainsString('closureReasons', $breadcrumbUrl);
        }
        self::assertStringContainsString('timeline_grain=quarter', $breadcrumbUrls[1]);
        self::assertStringContainsString('timeline_from=2026-04-01', $breadcrumbUrls[1]);
        self::assertStringContainsString('timeline_grain=week', $breadcrumbUrls[3]);
        self::assertStringContainsString('timeline_from=2026-04-27', $breadcrumbUrls[3]);
    }

    /**
     * The details table lists the source group with its facets and keeps the filters in its sort links.
     */
    public function testDetailsTableShowsFacetsAndSortLinks(): void
    {
        $client = self::createClient();
        $user = $this->loginAsClosureBetaUser($client);
        [, , $departmentId, $specialityId] = $this->seedGroupedClosures($user);

        $filterQuery = $this->closureFilterQuery($departmentId, $specialityId);

        $client->request(
            Request::METHOD_GET,
            '/statistics/closure-analytics/details?scope=public&period=all&'.$filterQuery,
        );
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('[data-testid="stats-closure-intervals"]', 'Source group');
        $this->assertSelectorExists('[data-testid="stats-closure-intervals"] a.badge.bg-blue-lt.text-blue');
        $this->assertSelectorTextNotContains('[data-testid="stats-closure-intervals"]', 'functional-group');
        $this->assertSelectorExists('[data-testid="stats-closure-intervals"] a.badge[href*="/statistics/closure-analytics/events/"]');
        $this->assertSelectorTextSame('[data-testid="stats-closure-intervals"] tbody tr td:nth-child(7) .data-table-cell__value', '1');
        $this->assertSelectorCount(2, '[data-testid="stats-closure-table-view"] .btn');
        $this->assertSelectorTextContains('[data-testid="stats-closure-table-view"]', 'Cluster');
        $this->assertSelectorTextContains('[data-testid="stats-closure-table-view"]', 'Single');
        $this->assertSelectorExists('[data-testid="stats-closure-table-view"] a[title="Events grouped in clusters"]');
        $this->assertSelectorExists('[data-testid="stats-closure-table-view"] a[title="Show events individually"]');
        $this->assertSelectorExists('[data-testid="stats-closure-table-view"] .btn-outline-secondary.active');
        // Table header buttons have the regular size, like the search field beside them (#954).
        $this->assertSelectorExists('[data-testid="data-table-configure"].btn-group');
        $this->assertSelectorNotExists('[data-testid="data-table-configure"].btn-group-sm');
        $this->assertSelectorExists('[data-testid="data-table-columns"].btn-outline-secondary');
        $this->assertSelectorTextContains('[data-testid="data-table-sort"]', 'Sort');
        $this->assertSelectorTextContains('[data-testid="data-table-columns"]', 'Columns');
        $this->assertSelectorExists('[data-testid="data-table-sort-form"]');
        $this->assertSelectorExists('[data-testid="data-table-sort-form"] select[name="sortBy"]');
        $this->assertSelectorExists('[data-testid="data-table-sort-form"] select[name="orderBy"]');
        $this->assertSelectorExists('[data-testid="data-table-sort-form"] select[name="limit"]');
        $this->assertSelectorNotExists('[data-testid="data-table-reset"]');
        $this->assertSelectorExists('[data-testid="stats-closure-intervals"] form[data-controller="data-table-columns"]');
        $this->assertSelectorExists('[data-testid="stats-closure-intervals"] th[aria-sort="descending"]');
        $this->assertSelectorExists('[data-testid="closure-event-facet-departments"] .dropdown');
        $this->assertSelectorTextContains('[data-testid="closure-event-facet-departments"]', 'Functional Closure Department A');
        $this->assertSelectorExists('[data-testid="closure-event-facet-departments"] .bg-red-lt');
        $this->assertSelectorTextContains('[data-testid="closure-event-facet-departments"]', 'Emergency care (SK1)');
        $sortUrl = $client->getCrawler()->filter('[data-testid="stats-closure-intervals"] th[aria-sort="descending"] a')->attr('href');
        self::assertNotNull($sortUrl);
        self::assertStringContainsString('sortBy=startsAt', $sortUrl);
        self::assertStringContainsString('orderBy=asc', $sortUrl);
        self::assertStringContainsString('closureDepartments', $sortUrl);
        self::assertStringContainsString('closureReasons', $sortUrl);
        self::assertStringNotContainsString('scope=public', $sortUrl);
        self::assertStringContainsString('period=all', $sortUrl);
        $this->assertSelectorNotExists('[data-testid="stats-closure-breakdowns"]');

        $client->request(
            Request::METHOD_GET,
            '/statistics/closure-analytics/details?scope=public&period=all&columns=hospital%2CclosureCount%2CsummedMinutes%2Creasons%2CclosureUnits&sortBy=actualMinutes&orderBy=asc&limit=50&'.$filterQuery,
        );
        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('[data-testid="stats-closure-intervals"] th[aria-sort="ascending"]');
        $this->assertSelectorExists('[data-testid="closure-event-facet-reasons"].bg-gray-lt');
        $this->assertSelectorTextContains('[data-testid="closure-event-facet-reasons"]', 'No bed capacity');
        $this->assertSelectorTextContains('[data-testid="closure-event-facet-closureUnits"]', 'Functional unit');
        $this->assertSelectorTextContains('[data-testid="stats-closure-intervals"]', '50 records');
    }

    /**
     * Event detail (overview and course tab) and interval detail of the seeded source group.
     */
    public function testEventAndIntervalDetailPagesShowTheTimelineAndAllocationLinks(): void
    {
        $client = self::createClient();
        $user = $this->loginAsClosureBetaUser($client);
        [$hospitalId, , $departmentId, $specialityId] = $this->seedGroupedClosures($user);
        // With a second own hospital the allocation link points at "my hospitals" instead of one hospital.
        $this->seedSecondHospital($user, $specialityId);

        $filterQuery = $this->closureFilterQuery($departmentId, $specialityId);

        $client->request(Request::METHOD_GET, sprintf(
            '/statistics/closure-analytics/events/%s?scope=public&period=all&%s',
            (string) $this->closureEventId($hospitalId, 'functional-group'),
            $filterQuery,
        ));
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('[data-testid="closure-event-title"]', 'Functional unit');
        $this->assertSelectorExists('[data-testid="closure-event-source-group-id"]');
        $this->assertSelectorTextContains('[data-testid="closure-event-source-group-id"]', 'functional-group');
        $this->assertSelectorExists('[data-testid="closure-event-local-group-label"]');
        $this->assertSelectorNotExists('[data-testid="closure-event-local-group-link"]');
        $this->assertSelectorExists('[data-testid="closure-event-timeline"]');
        $this->assertSelectorExists('[data-testid="closure-event-timeline"] .closure-timeline-hours');
        $this->assertSelectorTextContains('[data-testid="closure-event-timeline"]', '00:00');
        $this->assertSelectorExists('.closure-timeline-segment--grouped');
        $this->assertSelectorExists('[data-testid="closure-timeline-current"][aria-current="true"]');
        $this->assertSelectorTextContains('[data-testid="closure-timeline-current"]', 'Current');
        $this->assertSelectorExists('[data-testid="closure-timeline-jump"]');
        $this->assertSelectorCount(1, '[data-testid="closure-event-members"] tbody tr');
        $this->assertSelectorExists('[data-testid="closure-event-tab-overview"].active');
        $this->assertSelectorExists('[data-testid="closure-event-tab-course"]');
        $hospitalUrl = $client->getCrawler()->filter('[data-testid="closure-event-hospital"]')->attr('href');
        self::assertNotNull($hospitalUrl);
        self::assertStringContainsString('/explore/hospital/', $hospitalUrl);
        $window = trim($client->getCrawler()->filter('[data-testid="closure-event-window"]')->text());
        self::assertStringNotContainsString($window, $client->getCrawler()->filter('[data-testid="catalog-basic-info"]')->text());
        self::assertSelectorTextContains('[data-testid="closure-event-id"]', (string) $this->closureEventId($hospitalId, 'functional-group'));
        $this->assertSelectorExists('[data-testid="catalog-actions"]');
        $this->assertSelectorExists('.col-lg-4 [data-testid="closure-event-kpis"]');
        $this->assertSelectorNotExists('.col-lg-8 [data-testid="closure-event-kpis"]');
        $this->assertSelectorTextContains('[data-testid="closure-event-kpis"]', 'Individual closures');
        $this->assertSelectorTextContains('[data-testid="closure-event-kpis"]', 'Sum of individual durations');
        $this->assertSelectorTextContains('[data-testid="closure-event-kpis"]', 'Actual closure time');
        $this->assertSelectorTextNotContains('[data-testid="closure-event-kpis"]', 'Observed time with at least one closure');
        $this->assertSelectorCount(1, '.col-lg-4 [data-testid="closure-event-kpis"]');
        $sidebarHtml = $client->getCrawler()->filter('[data-testid="closure-event-detail"] > .col-lg-4')->html();
        self::assertLessThan(
            strpos($sidebarHtml, 'closure-event-kpis'),
            strpos($sidebarHtml, 'catalog-actions'),
        );
        $allocationsUrl = $client->getCrawler()->filter('[data-testid="closure-event-allocations"]')->attr('href');
        self::assertNotNull($allocationsUrl);
        self::assertStringContainsString('/explore/allocation', $allocationsUrl);
        self::assertStringContainsString('hospitalFilter=my_hospitals', $allocationsUrl);
        self::assertStringContainsString('createdFrom=2026-05-01', $allocationsUrl);
        self::assertStringContainsString('createdUntil=2026-05-01', $allocationsUrl);

        $client->request(Request::METHOD_GET, sprintf(
            '/statistics/closure-analytics/events/%s?scope=public&period=all&tab=course&%s',
            (string) $this->closureEventId($hospitalId, 'functional-group'),
            $filterQuery,
        ));
        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('[data-testid="closure-event-tab-course"].active');
        $this->assertSelectorExists('[data-testid="closure-event-pane-course"].active');
        $this->assertSelectorExists('[data-testid="closure-event-phase-during"].btn-primary');
        $this->assertSelectorExists('[data-testid="stats-closure-volume-series-scope"] .btn-primary');
        $this->assertSelectorNotExists('[data-testid="closure-event-populations"]');

        // The rebuild for the second hospital renews the analysis intervals, so look the id up again.
        $intervalId = (int) self::getContainer()->get(Connection::class)->fetchOne(
            <<<'SQL'
SELECT ai.id
FROM closure_analysis_interval ai
WHERE ai.hospital_id = :hospital_id
  AND ai.department_id = :department_id
  AND ai.source_group_id = 'functional-group'
SQL,
            ['hospital_id' => $hospitalId, 'department_id' => $departmentId],
        );
        $client->request(Request::METHOD_GET, sprintf(
            '/statistics/closure-analytics/intervals/%d?scope=public&period=all',
            $intervalId,
        ));
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('[data-testid="stats-closure-interval-detail"]', 'Functional Closure Department');
        $this->assertSelectorExists('[data-testid="closure-event-timeline"]');
        $this->assertSelectorTextContains('[data-testid="closure-event-timeline"]', '00:00');
        $intervalAllocationsUrl = $client->getCrawler()->filter('[data-testid="closure-event-allocations"]')->attr('href');
        self::assertNotNull($intervalAllocationsUrl);
        self::assertStringContainsString('/explore/allocation', $intervalAllocationsUrl);
        self::assertStringContainsString('createdFrom=2026-05-01', $intervalAllocationsUrl);
    }

    /**
     * Regression for #694: the pause statistics used to depend on the day of the month.
     */
    #[DataProvider('dayOfMonthProvider')]
    public function testDurationPausesDoNotDependOnTheDayOfTheMonth(string $now): void
    {
        self::mockTime(new \DateTimeImmutable($now, new \DateTimeZone('Europe/Berlin')));
        $client = self::createClient();
        $user = $this->loginAsClosureBetaUser($client);
        $this->seedGroupedClosures($user);

        $client->request(Request::METHOD_GET, '/statistics/closure-analytics/duration?scope=public&period=all');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('[data-testid="stats-closure-duration-pauses"]', 'Median gap without a closure');
        $this->assertSelectorTextNotContains('[data-testid="stats-closure-duration-pauses"]', 'Not computable');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function dayOfMonthProvider(): iterable
    {
        yield 'first of the month' => ['2026-07-01 00:30:00'];
        yield 'before the 10th' => ['2026-07-09 23:59:00'];
        yield 'on the 10th after 10:00' => ['2026-07-10 10:30:00'];
        yield 'end of the month' => ['2026-07-31 23:59:00'];
        yield 'date of the original failure' => ['2026-10-10 10:30:00'];
        yield 'new year' => ['2027-01-01 00:30:00'];
        yield 'one year after the fixed closures' => ['2027-06-15 12:00:00'];
    }

    public function testCoincidentUngroupedClosuresRenderAsClusterWithSharedDetail(): void
    {
        $client = self::createClient();
        $user = $this->loginAsClosureBetaUser($client);
        $state = StateFactory::createOne();
        $dispatch = DispatchAreaFactory::createOne(['state' => $state]);
        $hospital = HospitalFactory::createOne([
            'name' => 'Functional Cluster Hospital',
            'state' => $state,
            'dispatchArea' => $dispatch,
        ]);
        $speciality = SpecialityFactory::createOne(['name' => 'Functional Cluster Speciality']);
        $departmentA = DepartmentFactory::createOne(['name' => 'Functional Cluster Department A']);
        $departmentB = DepartmentFactory::createOne(['name' => 'Functional Cluster Department B']);
        $import = ImportFactory::createOne(['hospital' => $hospital, 'createdBy' => $user]);
        $connection = self::getContainer()->get(Connection::class);

        foreach ([$departmentA, $departmentB] as $department) {
            $connection->insert('closure_interval', [
                'hospital_id' => $hospital->getId(),
                'import_id' => $import->getId(),
                'speciality_id' => $speciality->getId(),
                'department_id' => $department->getId(),
                'starts_at' => '2026-07-15 10:00:00',
                'ends_at' => '2026-07-15 12:00:00',
                'care_level' => 'emergency',
                'reason' => 'no_bed_capacity',
                'facility_kind' => 'clinic',
                'closure_unit' => 'Cluster unit',
                'source_group_id' => null,
                'source_recorded_at' => '2026-07-15 09:00:00',
                'source_changed_at' => '2026-07-15 09:00:00',
            ]);
        }
        $this->rebuildClosureAnalysis();

        $query = sprintf(
            'scope=hospital&hospital=%d&period=month&year=2026&month=7',
            $hospital->getId(),
        );
        $client->request(
            Request::METHOD_GET,
            '/statistics/closure-analytics/details?'.$query.'&columns=startsAt%2Cevent%2CactualMinutes%2Cspecialities%2Cdepartments%2Creasons%2CclosureUnits',
        );
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('[data-testid="stats-closure-intervals"]', 'Cluster');
        $this->assertSelectorExists('[data-testid="stats-closure-intervals"] a.badge.bg-azure-lt.text-azure');
        $this->assertSelectorExists('[data-testid="closure-event-facet-departments"] .dropdown');
        $this->assertSelectorTextContains('[data-testid="closure-event-facet-departments"]', 'Functional Cluster Department A');
        $this->assertSelectorExists('[data-testid="closure-event-facet-departments"] .bg-red-lt');
        $this->assertSelectorTextContains('[data-testid="closure-event-facet-departments"]', 'Emergency care (SK1)');
        $this->assertSelectorTextContains('[data-testid="closure-event-facet-specialities"]', 'Functional Cluster Speciality');
        $this->assertSelectorTextContains('[data-testid="closure-event-facet-reasons"]', 'No bed capacity');
        $this->assertSelectorTextContains('[data-testid="closure-event-facet-closureUnits"]', 'Cluster unit');
        $clusterUrl = $client->getCrawler()
            ->filter('[data-testid="stats-closure-intervals"] a.badge[href*="/statistics/closure-analytics/events/"]')
            ->attr('href');
        self::assertNotNull($clusterUrl);
        self::assertMatchesRegularExpression('#/events/\\d+#', (string) $clusterUrl);

        $client->request(Request::METHOD_GET, $clusterUrl);
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('[data-testid="closure-event-title"]', 'Cluster of simultaneous closures');
        $this->assertSelectorNotExists('[data-testid="closure-event-local-groups"]');
        $this->assertSelectorNotExists('[data-testid="closure-event-header-local-group"]');
        $this->assertSelectorCount(2, '[data-testid="closure-event-members"] tbody tr');
        $clusterAllocationsUrl = $client->getCrawler()->filter('[data-testid="closure-event-allocations"]')->attr('href');
        self::assertNotNull($clusterAllocationsUrl);
        self::assertStringContainsString('hospitalFilter='.$hospital->getId(), $clusterAllocationsUrl);
        self::assertStringContainsString('createdFrom=2026-07-15', $clusterAllocationsUrl);
        self::assertStringContainsString('createdUntil=2026-07-15', $clusterAllocationsUrl);

        $client->request(Request::METHOD_GET, '/statistics/closure-analytics/details?'.$query.'&tableView=intervals');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('[data-testid="stats-closure-intervals"]', 'Individual closure intervals');
        $this->assertSelectorCount(2, '[data-testid="stats-closure-event-row"]');
        $this->assertSelectorTextContains('[data-testid="stats-closure-intervals"]', 'Functional Cluster Speciality');
        $this->assertSelectorTextContains('[data-testid="stats-closure-intervals"]', 'Functional Cluster Department A');
        $this->assertSelectorTextContains('[data-testid="stats-closure-intervals"]', 'Functional Cluster Department B');
        $this->assertSelectorTextContains('[data-testid="stats-closure-intervals"]', 'Cluster unit');
        $intervalSortUrl = $client->getCrawler()
            ->filter('[data-testid="stats-closure-intervals"] th a')
            ->last()
            ->attr('href');
        self::assertNotNull($intervalSortUrl);
        self::assertStringContainsString('tableView=intervals', $intervalSortUrl);
        self::assertStringContainsString('scope=hospital', $intervalSortUrl);
        self::assertStringContainsString('period=month', $intervalSortUrl);

        $client->request(
            Request::METHOD_GET,
            '/statistics/closure-analytics/timeline/frame?'.$query.'&timeline_grain=day&timeline_from=2026-07-15',
        );
        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('.closure-timeline-segment--cluster');
        $timelineUrl = $client->getCrawler()->filter('.closure-timeline-segment')->first()->attr('href');
        self::assertNotNull($timelineUrl);
        self::assertStringContainsString('/statistics/closure-analytics/events/', $timelineUrl);
    }

    public function testEventDetailTimelineLinksSameDayDepartmentContext(): void
    {
        $client = self::createClient();
        $user = $this->loginAsClosureBetaUser($client);
        $state = StateFactory::createOne();
        $dispatch = DispatchAreaFactory::createOne(['state' => $state]);
        $hospital = HospitalFactory::createOne([
            'name' => 'Same Day Context Hospital',
            'state' => $state,
            'dispatchArea' => $dispatch,
        ]);
        $speciality = SpecialityFactory::createOne(['name' => 'Same Day Speciality']);
        $department = DepartmentFactory::createOne(['name' => 'Same Day Department']);
        $otherDepartment = DepartmentFactory::createOne(['name' => 'Other Day Department']);
        $import = ImportFactory::createOne(['hospital' => $hospital, 'createdBy' => $user]);
        $connection = self::getContainer()->get(Connection::class);

        $connection->insert('closure_interval', [
            'hospital_id' => $hospital->getId(),
            'import_id' => $import->getId(),
            'speciality_id' => $speciality->getId(),
            'department_id' => $department->getId(),
            'starts_at' => '2026-08-12 10:00:00',
            'ends_at' => '2026-08-12 12:00:00',
            'care_level' => 'emergency',
            'reason' => 'no_bed_capacity',
            'facility_kind' => 'clinic',
            'closure_unit' => 'Context unit',
            'source_group_id' => 'same-day-group',
            'source_recorded_at' => '2026-08-12 09:00:00',
            'source_changed_at' => '2026-08-12 09:00:00',
        ]);
        $connection->insert('closure_interval', [
            'hospital_id' => $hospital->getId(),
            'import_id' => $import->getId(),
            'speciality_id' => $speciality->getId(),
            'department_id' => $department->getId(),
            'starts_at' => '2026-08-12 14:00:00',
            'ends_at' => '2026-08-12 16:00:00',
            'care_level' => 'emergency',
            'reason' => 'no_bed_capacity',
            'facility_kind' => 'clinic',
            'closure_unit' => 'Context unit',
            'source_group_id' => null,
            'source_recorded_at' => '2026-08-12 13:00:00',
            'source_changed_at' => '2026-08-12 13:00:00',
        ]);
        $connection->insert('closure_interval', [
            'hospital_id' => $hospital->getId(),
            'import_id' => $import->getId(),
            'speciality_id' => $speciality->getId(),
            'department_id' => $otherDepartment->getId(),
            'starts_at' => '2026-08-12 18:00:00',
            'ends_at' => '2026-08-12 19:00:00',
            'care_level' => 'emergency',
            'reason' => 'no_bed_capacity',
            'facility_kind' => 'clinic',
            'closure_unit' => 'Context unit',
            'source_group_id' => null,
            'source_recorded_at' => '2026-08-12 17:00:00',
            'source_changed_at' => '2026-08-12 17:00:00',
        ]);
        $this->rebuildClosureAnalysis();

        $eventKey = rawurlencode((string) $this->closureEventId((int) $hospital->getId(), 'same-day-group'));
        $client->request(
            Request::METHOD_GET,
            '/statistics/closure-analytics/events/'.$eventKey.'?scope=public&period=all',
        );
        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('[data-testid="closure-timeline-context"]');
        $this->assertSelectorExists('[data-testid="closure-timeline-context-legend"]');
        $this->assertSelectorTextContains('[data-testid="closure-timeline-context-legend"]', 'Other individual closure');
        $contextUrl = $client->getCrawler()->filter('[data-testid="closure-timeline-context"]')->attr('href');
        self::assertNotNull($contextUrl);
        self::assertStringContainsString('/statistics/closure-analytics/intervals/', $contextUrl);
        self::assertSelectorTextNotContains('[data-testid="closure-event-timeline"]', 'Other Day Department');

        $client->request(Request::METHOD_GET, $contextUrl);
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('[data-testid="closure-event-title"]', 'Same Day Department');
        $this->assertSelectorTextContains('body', '14:00');
    }

    /**
     * #1021: German readers see a German weekday and the urgency as "Notfallversorgung (SK1)", shortened to "SK1"
     * on very narrow screens. 12 August 2026 is a Wednesday.
     */
    public function testEventDetailShowsGermanWeekdayAndUrgencyWithSkCode(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne(['roles' => [UserRole::USER, UserRole::PARTICIPANT]]);
        $client->followRedirects(true);
        $client->loginUser($user);
        $hospital = HospitalFactory::createOne(['name' => 'Weekday Hospital']);
        $import = ImportFactory::createOne(['hospital' => $hospital, 'createdBy' => $user]);
        self::getContainer()->get(Connection::class)->insert('closure_interval', [
            'hospital_id' => $hospital->getId(),
            'import_id' => $import->getId(),
            'speciality_id' => SpecialityFactory::createOne()->getId(),
            'department_id' => DepartmentFactory::createOne(['name' => 'Weekday Department'])->getId(),
            'starts_at' => '2026-08-12 10:00:00',
            'ends_at' => '2026-08-12 12:00:00',
            'care_level' => 'emergency',
            'reason' => 'no_bed_capacity',
            'facility_kind' => 'clinic',
            'source_group_id' => 'weekday-group',
            'source_recorded_at' => '2026-08-12 09:00:00',
            'source_changed_at' => '2026-08-12 09:00:00',
        ]);
        $this->rebuildClosureAnalysis();

        $eventKey = rawurlencode((string) $this->closureEventId((int) $hospital->getId(), 'weekday-group'));
        $crawler = $client->request(Request::METHOD_GET, '/statistics/closure-analytics/events/'.$eventKey.'?scope=public&period=all', server: ['HTTP_ACCEPT_LANGUAGE' => 'de']);

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('[data-testid="closure-event-timeline"]', 'Mittwoch, 12.08.2026');
        $this->assertSelectorTextContains('[data-testid="closure-event-timeline"]', 'Notfallversorgung (SK1)');
        $short = $crawler->filter('[data-testid="closure-event-timeline"] .d-sm-none');
        self::assertGreaterThan(0, $short->count());
        self::assertSame('SK1', $short->first()->text());
        self::assertSame('Notfallversorgung (SK1)', $short->first()->attr('title'));
    }

    public function testEventAndIntervalDetailListOverlappingAllocationsByDepartmentWindow(): void
    {
        $client = self::createClient();
        $user = $this->loginAsClosureBetaUser($client);
        [$hospitalId, $intervalId, $departmentAId] = $this->seedGroupedClosures($user);
        $hospital = HospitalFactory::find($hospitalId);
        $departmentA = DepartmentFactory::find($departmentAId);
        $departmentB = DepartmentFactory::find(['name' => 'Functional Closure Department B']);
        $speciality = SpecialityFactory::find(['name' => 'Functional Closure Speciality A']);
        $import = ImportFactory::find(['hospital' => $hospital]);
        AssignmentFactory::createOne(['name' => 'Overlap Assign']);
        IndicationRawFactory::createOne(['name' => 'Overlap Raw', 'code' => 811]);
        $indication = IndicationNormalizedFactory::createOne(['name' => 'During Closure']);
        $berlin = new \DateTimeZone('Europe/Berlin');
        $defaults = [
            'import' => $import,
            'hospital' => $hospital,
            'state' => $hospital->getState(),
            'dispatchArea' => $hospital->getDispatchArea(),
            'speciality' => $speciality,
            'urgency' => AllocationUrgency::EMERGENCY,
            'arrivalAt' => new \DateTimeImmutable('2026-05-01 11:30:00', $berlin),
        ];
        $included = AllocationFactory::createOne([
            ...$defaults,
            'department' => $departmentA,
            'createdAt' => new \DateTimeImmutable('2026-05-01 10:30:00', $berlin),
            'indicationNormalized' => $indication,
        ]);
        AllocationFactory::createOne([
            ...$defaults,
            'department' => $departmentB,
            'createdAt' => new \DateTimeImmutable('2026-05-01 10:45:00', $berlin),
        ]);
        AllocationFactory::createOne([
            ...$defaults,
            'department' => $departmentA,
            'createdAt' => new \DateTimeImmutable('2026-05-01 09:00:00', $berlin),
        ]);

        $eventKey = rawurlencode((string) $this->closureEventId($hospitalId, 'functional-group'));
        $this->rebuildProjection((int) $import->getId());
        $client->request(
            Request::METHOD_GET,
            '/statistics/closure-analytics/events/'.$eventKey.'?scope=public&period=all&tab=course&phase=during',
        );
        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('[data-testid="closure-event-phase-during"].btn-primary');
        $this->assertSelectorCount(2, '[data-testid="closure-event-assignment-link"]');
        $this->assertSelectorTextContains('[data-testid="closure-event-assignments"]', 'Functional Closure Department A');
        $this->assertSelectorTextContains('[data-testid="closure-event-assignments"]', 'Functional Closure Department B');
        $link = $client->getCrawler()->filter('[data-testid="closure-event-assignment-link"]')->first()->attr('href');
        self::assertNotNull($link);
        self::assertStringContainsString('/explore/allocation/'.$included->getPublicIdString(), $link);

        $client->request(
            Request::METHOD_GET,
            sprintf('/statistics/closure-analytics/intervals/%d?scope=public&period=all', $intervalId),
        );
        $this->assertResponseIsSuccessful();
        $this->assertSelectorCount(1, '[data-testid="closure-overlapping-allocation-row"]');
        $this->assertSelectorTextContains('[data-testid="closure-overlapping-allocations"]', 'Functional Closure Department A');
        $this->assertSelectorTextNotContains('[data-testid="closure-overlapping-allocations"]', 'Functional Closure Department B');

        $client->request(
            Request::METHOD_GET,
            '/statistics/closure-analytics/events/'.$this->closureEventId($hospitalId, 'previous-month-group').'?scope=public&period=all&tab=course&phase=during',
        );
        $this->assertResponseIsSuccessful();
        $this->assertSelectorNotExists('[data-testid="closure-event-assignment-link"]');
    }

    public function testEventCourseAssignmentPaginationLinksTargetTurboFrame(): void
    {
        $client = self::createClient();
        $user = $this->loginAsClosureBetaUser($client);
        [$hospitalId, , $departmentAId] = $this->seedGroupedClosures($user);
        $hospital = HospitalFactory::find($hospitalId);
        $departmentA = DepartmentFactory::find($departmentAId);
        $speciality = SpecialityFactory::find(['name' => 'Functional Closure Speciality A']);
        $import = ImportFactory::find(['hospital' => $hospital]);
        AssignmentFactory::createOne(['name' => 'Course Pagination Assign']);
        IndicationRawFactory::createOne(['name' => 'Course Pagination Raw', 'code' => 812]);
        IndicationNormalizedFactory::createOne(['name' => 'Course Pagination Indication']);
        $defaults = [
            'import' => $import,
            'hospital' => $hospital,
            'state' => $hospital->getState(),
            'dispatchArea' => $hospital->getDispatchArea(),
            'speciality' => $speciality,
            'department' => $departmentA,
            'urgency' => AllocationUrgency::EMERGENCY,
            'arrivalAt' => new \DateTimeImmutable('2026-05-01 11:30:00'),
        ];
        for ($minute = 0; $minute <= ClosureEventAllocationQuery::PAGE_SIZE; ++$minute) {
            AllocationFactory::createOne([
                ...$defaults,
                'createdAt' => new \DateTimeImmutable(sprintf('2026-05-01 10:%02d:00', $minute)),
                'indicationNormalized' => IndicationNormalizedFactory::random(),
            ]);
        }

        $eventId = $this->closureEventId($hospitalId, 'functional-group');
        $this->rebuildProjection((int) $import->getId());
        $client->request(
            Request::METHOD_GET,
            sprintf(
                '/statistics/closure-analytics/events/%d?scope=public&period=all&tab=course&phase=during&volumeSeries=speciality',
                $eventId,
            ),
        );
        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('[data-testid="closure-event-assignments"] .pagination');

        $paginationLinks = $client->getCrawler()->filter(
            '[data-testid="closure-event-assignments"] .pagination a[href*="assignmentPage="]',
        );
        self::assertGreaterThan(0, $paginationLinks->count());
        foreach ($paginationLinks as $link) {
            self::assertSame('stats-closure-event-assignments', $link->attributes->getNamedItem('data-turbo-frame')?->nodeValue);
        }

        $pageTwoHref = null;
        foreach ($paginationLinks as $link) {
            $href = $link->attributes->getNamedItem('href')?->nodeValue;
            if (null !== $href && str_contains($href, 'assignmentPage=2')) {
                $pageTwoHref = $href;
                break;
            }
        }
        self::assertNotNull($pageTwoHref);

        $client->request(Request::METHOD_GET, $pageTwoHref, server: [
            'HTTP_Turbo-Frame' => 'stats-closure-event-assignments',
        ]);
        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('turbo-frame#stats-closure-event-assignments');
        $this->assertSelectorNotExists('[data-testid="closure-event-tab-overview"]');
    }

    public function testEventCourseAssignmentsFollowVolumeSeriesScope(): void
    {
        $client = self::createClient();
        $user = $this->loginAsClosureBetaUser($client);
        [$hospitalId] = $this->seedGroupedClosures($user);
        self::getContainer()->get(ClosureVolumeProjectionRebuildInterface::class)->rebuild();
        $eventId = $this->closureEventId($hospitalId, 'functional-group');

        $client->request(
            Request::METHOD_GET,
            sprintf(
                '/statistics/closure-analytics/events/%d?scope=public&period=all&tab=course&phase=during',
                $eventId,
            ),
        );
        $this->assertResponseIsSuccessful();
        $this->assertSelectorNotExists('[data-testid="closure-event-populations"]');
        $this->assertSelectorTextNotContains('[data-testid="closure-event-assignments"]', 'Matches the charts');
        $this->assertSelectorExists('[data-testid="stats-closure-volume-series-scope"]');
        $departmentScopeHref = $client->getCrawler()->filter('[data-testid="stats-closure-volume-series-scope"] a')->first()->attr('href');
        self::assertNotNull($departmentScopeHref);
        self::assertStringNotContainsString('volumeSeries=', $departmentScopeHref);

        $client->request(
            Request::METHOD_GET,
            sprintf(
                '/statistics/closure-analytics/events/%d?scope=public&period=all&tab=course&phase=during&population=speciality',
                $eventId,
            ),
        );
        $this->assertResponseIsSuccessful();
        $specialityScopeHref = $client->getCrawler()->filter('[data-testid="stats-closure-volume-series-scope"] a')->eq(1)->attr('href');
        self::assertNotNull($specialityScopeHref);
        self::assertStringContainsString('volumeSeries=speciality', $specialityScopeHref);
        self::assertStringNotContainsString('population=', $specialityScopeHref);
    }

    public function testProvisionalEventsAreMarkedAndFiltered(): void
    {
        $client = self::createClient();
        $user = $this->loginAsClosureBetaUser($client);
        [$hospitalId] = $this->seedGroupedClosures($user);
        self::getContainer()->get(ClosureVolumeProjectionRebuildInterface::class)->rebuild();
        $eventId = $this->closureEventId($hospitalId, 'functional-group');

        $client->request(Request::METHOD_GET, sprintf('/statistics/closure-analytics/events/%d?scope=public&period=all&tab=course', $eventId));
        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('[data-testid="closure-event-provisional"]');
        $this->assertSelectorExists('[data-testid="stats-closure-volume-metric-relevance"]');

        $client->request(Request::METHOD_GET, '/statistics/closure-analytics/events?scope=public&period=all&closureResultStates[]=provisional');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('[data-testid="closure-filter-result-states"] option[value="provisional"][selected]');

        $client->request(Request::METHOD_GET, '/statistics/closure-analytics/details?scope=public&period=all&closureResultStates[]=provisional');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('[data-testid="closure-event-provisional"]');

        $client->request(Request::METHOD_GET, '/statistics/closure-analytics/details?scope=public&period=all&closureResultStates[]=final');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorNotExists('[data-testid="closure-event-provisional"]');
    }

    public function testEventCourseVolumeSeriesScopeToggle(): void
    {
        $client = self::createClient();
        $user = $this->loginAsClosureBetaUser($client);
        [$hospitalId] = $this->seedGroupedClosures($user);
        self::getContainer()->get(ClosureVolumeProjectionRebuildInterface::class)->rebuild();
        $eventId = $this->closureEventId($hospitalId, 'functional-group');

        $client->request(
            Request::METHOD_GET,
            sprintf(
                '/statistics/closure-analytics/events/%d?scope=public&period=all&tab=course',
                $eventId,
            ),
        );
        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('[data-testid="stats-closure-volume-series-scope"]');
        $html = $client->getCrawler()->filter('[data-closure-analytics-charts-payload-value]')->attr('data-closure-analytics-charts-payload-value');
        self::assertNotNull($html);
        self::assertStringContainsString('"referenceAreaRatio":', $html);
        self::assertStringNotContainsString('"referenceObserved":', $html);

        $client->request(
            Request::METHOD_GET,
            sprintf(
                '/statistics/closure-analytics/events/%d?scope=public&period=all&tab=course&volumeSeries=speciality',
                $eventId,
            ),
        );
        $this->assertResponseIsSuccessful();
        $html = $client->getCrawler()->filter('[data-closure-analytics-charts-payload-value]')->attr('data-closure-analytics-charts-payload-value');
        self::assertNotNull($html);
        self::assertStringNotContainsString('"referenceAreaRatio":', $html);
    }

    public function testOverviewShowsImportGapsOnlyForASingleHospital(): void
    {
        $client = self::createClient();
        $user = $this->loginAsClosureBetaUser($client);
        $state = StateFactory::createOne();
        $dispatch = DispatchAreaFactory::createOne(['state' => $state]);
        $hospital = HospitalFactory::createOne(['state' => $state, 'dispatchArea' => $dispatch, 'owner' => $user, 'createdBy' => $user]);
        HospitalFactory::createOne(['state' => $state, 'dispatchArea' => $dispatch, 'owner' => $user, 'createdBy' => $user]);
        // A one-day gap at a month start would be bridged (#1019), so the one-day gap lies inside April.
        foreach ([['2026-01-01', '2026-02-01'], ['2026-03-01', '2026-04-10'], ['2026-04-11', '2026-05-01']] as [$startsAt, $endsAt]) {
            ImportFactory::createOne([
                'hospital' => $hospital,
                'createdBy' => $user,
                'type' => ImportType::ALLOCATION,
                'status' => ImportStatus::COMPLETED,
                'exportStartsAt' => new \DateTimeImmutable($startsAt),
                'exportEndsAt' => new \DateTimeImmutable($endsAt),
                'exportPeriodSource' => ImportExportPeriodSource::DERIVED,
            ]);
        }
        ImportFactory::createOne(['hospital' => $hospital, 'createdBy' => $user, 'type' => ImportType::CLOSURE, 'status' => ImportStatus::COMPLETED]);

        $client->request(Request::METHOD_GET, sprintf('/statistics/closure-analytics?scope=hospital&hospital=%d&period=all', $hospital->getId()));

        $this->assertResponseIsSuccessful();
        $this->loadLazyFrames($client);
        $this->assertSelectorExists('[data-testid="stats-closure-data-coverage"]');
        $this->assertSelectorTextContains('[data-testid="stats-closure-data-coverage-allocations"]', '01.01.2026 – 30.04.2026');
        $this->assertSelectorTextContains('[data-testid="stats-closure-data-coverage-allocations-gaps"]', '01.02.2026 – 28.02.2026 (28 days)');
        $this->assertSelectorTextContains('[data-testid="stats-closure-data-coverage-allocations-gaps"]', '10.04.2026 (1 day)');
        $this->assertSelectorExists('[data-testid="stats-closure-data-coverage-closures-without-period"]');
        $this->assertSelectorNotExists('[data-testid="stats-closure-data-coverage-closures-gaps"]');

        $client->request(Request::METHOD_GET, '/statistics/closure-analytics?scope=public&period=all');

        $this->assertResponseIsSuccessful();
        $this->loadLazyFrames($client);
        $this->assertSelectorNotExists('[data-testid="stats-closure-data-coverage"]', 'Two accessible hospitals: no single hospital to describe.');
    }

    private function closureFilterQuery(int $departmentId, int $specialityId): string
    {
        return sprintf(
            'closureDepartments[]=%d&closureSpecialities[]=%d&closureCareLevels[]=emergency&closureReasons[]=no_bed_capacity',
            $departmentId,
            $specialityId,
        );
    }

    /**
     * A second hospital of the same user with one closure in February 2026, in another state and department.
     */
    private function seedSecondHospital(User $user, int $specialityId): int
    {
        $secondState = StateFactory::createOne();
        $secondDispatch = DispatchAreaFactory::createOne(['state' => $secondState]);
        $secondHospital = HospitalFactory::createOne([
            'name' => 'Functional Closure Hospital B',
            'state' => $secondState,
            'dispatchArea' => $secondDispatch,
            'owner' => $user,
            'createdBy' => $user,
        ]);
        $secondDepartment = DepartmentFactory::createOne(['name' => 'Functional Closure Hospital B Department']);
        $secondImport = ImportFactory::createOne(['hospital' => $secondHospital, 'createdBy' => $user]);
        self::getContainer()->get(Connection::class)->insert('closure_interval', [
            'hospital_id' => $secondHospital->getId(),
            'import_id' => $secondImport->getId(),
            'speciality_id' => $specialityId,
            'department_id' => $secondDepartment->getId(),
            'starts_at' => '2026-02-15 10:00:00',
            'ends_at' => '2026-02-15 11:00:00',
            'care_level' => 'inpatient',
            'reason' => 'no_bed_capacity',
            'facility_kind' => 'clinic',
            'closure_unit' => 'Second unit',
            'source_group_id' => 'second-hospital-group',
            'source_recorded_at' => '2026-05-01 09:00:00',
            'source_changed_at' => '2026-05-01 09:00:00',
        ]);
        $this->rebuildClosureAnalysis();

        return $secondHospital->getId();
    }

    private function currentMonthStart(): \DateTimeImmutable
    {
        return Clock::get()->now()
            ->setTimezone(new \DateTimeZone('Europe/Berlin'))
            ->modify('first day of this month 00:00:00');
    }

    private function loginAsClosureBetaUser(KernelBrowser $client): User
    {
        $user = UserFactory::createOne([
            'roles' => [UserRole::USER, UserRole::PARTICIPANT],
        ]);
        $client->followRedirects(true);
        $client->loginUser($user);

        return $user;
    }

    /**
     * @return array{int, int, int, int}
     */
    private function seedGroupedClosures(User $user): array
    {
        $state = StateFactory::createOne();
        $dispatch = DispatchAreaFactory::createOne(['state' => $state]);
        $hospital = HospitalFactory::createOne([
            'name' => 'Functional Closure Hospital',
            'state' => $state,
            'dispatchArea' => $dispatch,
            'owner' => $user,
            'createdBy' => $user,
        ]);
        $specialityA = SpecialityFactory::createOne(['name' => 'Functional Closure Speciality A']);
        $specialityB = SpecialityFactory::createOne(['name' => 'Functional Closure Speciality B']);
        $departmentA = DepartmentFactory::createOne(['name' => 'Functional Closure Department A']);
        $departmentB = DepartmentFactory::createOne(['name' => 'Functional Closure Department B']);
        $import = ImportFactory::createOne(['hospital' => $hospital, 'createdBy' => $user]);
        $connection = self::getContainer()->get(Connection::class);

        foreach ([
            [$departmentA, $specialityA, 'emergency'],
            [$departmentA, $specialityA, 'inpatient'],
            [$departmentB, $specialityB, 'inpatient'],
        ] as [$department, $speciality, $careLevel]) {
            $connection->insert('closure_interval', [
                'hospital_id' => $hospital->getId(),
                'import_id' => $import->getId(),
                'speciality_id' => $speciality->getId(),
                'department_id' => $department->getId(),
                'starts_at' => '2026-05-01 10:00:00',
                'ends_at' => '2026-05-01 12:00:00',
                'care_level' => $careLevel,
                'reason' => 'no_bed_capacity',
                'facility_kind' => 'clinic',
                'closure_unit' => 'Functional unit',
                'source_group_id' => 'functional-group',
                'source_recorded_at' => '2026-05-01 09:00:00',
                'source_changed_at' => '2026-05-01 09:00:00',
            ]);
        }
        // Keep the second closure in the past on every day of the month, so the
        // duration load window (capped at the clock) always contains both closures.
        $previousMonthClosure = $this->currentMonthStart()->modify('-1 month +9 days')->setTime(10, 0);
        $connection->insert('closure_interval', [
            'hospital_id' => $hospital->getId(),
            'import_id' => $import->getId(),
            'speciality_id' => $specialityB->getId(),
            'department_id' => $departmentB->getId(),
            'starts_at' => $previousMonthClosure->format('Y-m-d H:i:s'),
            'ends_at' => $previousMonthClosure->modify('+2 hours')->format('Y-m-d H:i:s'),
            'care_level' => 'inpatient',
            'reason' => 'no_bed_capacity',
            'facility_kind' => 'clinic',
            'closure_unit' => 'Functional unit',
            'source_group_id' => 'previous-month-group',
            'source_recorded_at' => $previousMonthClosure->modify('-1 hour')->format('Y-m-d H:i:s'),
            'source_changed_at' => $previousMonthClosure->modify('-1 hour')->format('Y-m-d H:i:s'),
        ]);

        $this->rebuildClosureAnalysis();
        self::getContainer()->get(ClosureVolumeProjectionRebuildInterface::class)->rebuild();
        $intervalId = (int) $connection->fetchOne(
            <<<'SQL'
SELECT ai.id
FROM closure_analysis_interval ai
WHERE ai.hospital_id = :hospital_id
  AND ai.department_id = :department_id
  AND ai.source_group_id = 'functional-group'
SQL,
            [
                'hospital_id' => $hospital->getId(),
                'department_id' => $departmentA->getId(),
            ],
        );

        return [$hospital->getId(), $intervalId, $departmentA->getId(), $specialityA->getId()];
    }

    /**
     * Closure Analytics counts only allocations in the projection (#1790).
     */
    private function rebuildProjection(int $importId): void
    {
        self::getContainer()->get(\App\Statistics\Application\Contract\AllocationStatsProjectionRebuildInterface::class)->rebuildForImport($importId);
    }
}
