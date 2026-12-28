<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Functional\Controller;

use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\SpecialityFactory;
use App\User\Domain\Factory\UserFactory;
use Doctrine\DBAL\Connection;
use Symfony\Component\HttpFoundation\Request;

/**
 * #1041: every number of the overview reads the filter drawer.
 *
 * June 2025, seven cases in three hospitals:
 * - hospital A: urgency 1 aged 10 (Alpha), 45 (Alpha) and 85 (Beta); urgency 2 aged 50 and 60 (Beta)
 * - hospital B: urgency 2 aged 30 (Beta)
 * - hospital C: urgency 2 aged 70 (Beta)
 *
 * With urgency = 1 three cases remain, all of hospital A.
 */
final class DashboardControllerDrawerFilterTest extends DashboardControllerTestCase
{
    private const string PERIOD = 'scope=public&period=month&year=2025&month=6';

    private int $alpha;

    private int $beta;

    public function testTheOverviewCountsOnlyTheCasesTheDrawerKeeps(): void
    {
        $client = $this->createClientAsAdministrator();
        $this->arrangeCases();

        $client->request(Request::METHOD_GET, '/statistics/?'.self::PERIOD.'&urgency=1');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="statistics-filters-drawer-trigger"]');
        self::assertSelectorExists('[data-testid="statistics-filters-drawer"]');
        self::assertSelectorExists('[data-testid="statistics-filters-active"]');
        self::assertSelectorTextContains('[data-testid="stats-hospital-summary"]', '3');
        // Age groups from the overview's own counts: 10 → 0–17, 45 → 40–49, 85 → 80–89.
        $chart = $client->getCrawler()->filter('[data-testid="stats-embedded-analysis-chart-page-counts"]');
        self::assertCount(1, $chart);
        self::assertSame('[1,0,0,1,0,0,0,1,0]', $chart->attr('data-age-group-values'));
    }

    /**
     * #1858: without a drawer filter the card also draws the page counts, which carry the small-cell rule; the
     * explorer analysis is no longer run on the overview.
     */
    public function testWithoutDrawerFilterTheAgeGroupCardDrawsThePageCounts(): void
    {
        $client = $this->createClientAsAdministrator();
        $this->arrangeCases();

        $client->request(Request::METHOD_GET, '/statistics/?'.self::PERIOD);

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-testid="statistics-filters-active"]');
        self::assertSelectorExists('[data-testid="stats-embedded-analysis-chart-page-counts"]');
        self::assertSelectorNotExists('[data-testid="stats-embedded-analysis-chart"]');
    }

    public function testTopReportsShareTheFilteredCases(): void
    {
        $client = $this->createClientAsAdministrator();
        $this->arrangeCases();

        $client->request(Request::METHOD_GET, '/statistics/overview/top-reports?'.self::PERIOD.'&urgency=1');

        self::assertResponseIsSuccessful();
        // Alpha 2 of 3 = 66.7 %, Beta 1 of 3 = 33.3 %; without the filter Beta would lead with 5 of 7.
        $rows = $client->getCrawler()->filter('[data-testid="stats-overview-top-specialities"] tbody tr');
        self::assertCount(2, $rows);
        self::assertSame(['1 Alpha 2 66.7%', '2 Beta 1 33.3%'], $rows->each(
            static fn ($row): string => (string) preg_replace('/\s+/', ' ', trim($row->text())),
        ));
    }

    public function testTheSelfBenchmarkUsesTheFilteredCases(): void
    {
        $client = $this->createClientAsAdministrator();
        $this->arrangeCases();

        $client->request(Request::METHOD_GET, '/statistics/overview/self-benchmark?'.self::PERIOD.'&urgency=1');

        self::assertResponseIsSuccessful();
        // Median of 10, 45 and 85; all seven cases would give 50.
        self::assertSelectorTextContains('[data-testid="stats-executive-kpi-median_age"]', '45.0');
    }

    public function testAMonthWithoutCasesShowsOneNoteInsteadOfTheCards(): void
    {
        $client = $this->createClientAsAdministrator();
        $this->arrangeCases();

        $client->request(Request::METHOD_GET, '/statistics/?scope=public&period=month&year=2025&month=5');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-testid="stats-overview-empty"]', 'No cases for this selection');
        self::assertSelectorNotExists('[data-testid="stats-hospital-summary"]');
        self::assertSelectorNotExists('[data-testid="stats-charts"]');
        self::assertSelectorExists('[data-testid="stats-period-navigation"]');
    }

    public function testAFilterWithoutCasesOffersTheReset(): void
    {
        $client = $this->createClientAsAdministrator();
        $this->arrangeCases();

        $client->request(Request::METHOD_GET, '/statistics/?'.self::PERIOD.'&urgency=3');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-testid="stats-overview-empty"]', 'No results for the current filters');
        self::assertSelectorTextContains('[data-testid="stats-overview-empty"]', 'Reset filters');
    }

    public function testASingleCaseKeepsTheCards(): void
    {
        $client = $this->createClientAsAdministrator();
        $this->arrangeCases();

        $client->request(Request::METHOD_GET, '/statistics/?'.self::PERIOD.'&urgency=1&speciality='.$this->beta);

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-testid="stats-overview-empty"]');
        self::assertSelectorTextContains('[data-testid="stats-hospital-summary"]', '1');
    }

    public function testTheComparisonRuleIsCheckedOnTheFilteredCases(): void
    {
        $client = $this->createClientAsRoleUser();
        $this->arrangeCases();

        // Three hospitals with 5, 1 and 1 cases: the largest holds 71 % (≤ 85 %), so the figures are shown.
        $client->request(Request::METHOD_GET, '/statistics/?'.self::PERIOD);
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-testid="stats-comparison-withheld"]');
        // A hidden total ("< 10") is not an empty selection (#2996).
        self::assertSelectorTextContains('[data-testid="stats-hospital-summary"]', '< 10');
        self::assertSelectorNotExists('[data-testid="stats-overview-empty"]');

        // Urgency 1 leaves hospital A alone: fewer than three hospitals, so the figures are withheld.
        $client->request(Request::METHOD_GET, '/statistics/?'.self::PERIOD.'&urgency=1');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="stats-comparison-withheld"]');
        self::assertSelectorNotExists('[data-testid="stats-overview-empty"]');
        // The notice offers the drawer, so the filter can be loosened (#1857).
        self::assertSelectorExists('[data-testid="stats-comparison-withheld-filters-open"]');
    }

    private function arrangeCases(): void
    {
        $this->alpha = (int) SpecialityFactory::createOne(['name' => 'Alpha'])->getId();
        $this->beta = (int) SpecialityFactory::createOne(['name' => 'Beta'])->getId();
        // Own owners: the factory would otherwise pick the logged-in user, whose own hospitals never trigger the rule.
        $a = (int) HospitalFactory::createOne(['name' => 'Klinikum A', 'isParticipating' => true, 'owner' => UserFactory::createOne()])->getId();
        $b = (int) HospitalFactory::createOne(['name' => 'Klinikum B', 'isParticipating' => true, 'owner' => UserFactory::createOne()])->getId();
        $c = (int) HospitalFactory::createOne(['name' => 'Klinikum C', 'isParticipating' => true, 'owner' => UserFactory::createOne()])->getId();

        $this->case($a, 1, 10, $this->alpha, 2);
        $this->case($a, 1, 45, $this->alpha, 3);
        $this->case($a, 1, 85, $this->beta, 4);
        $this->case($a, 2, 50, $this->beta, 5);
        $this->case($a, 2, 60, $this->beta, 6);
        $this->case($b, 2, 30, $this->beta, 9);
        $this->case($c, 2, 70, $this->beta, 10);
    }

    private function case(int $hospitalId, int $urgency, int $age, int $specialityId, int $day): void
    {
        $connection = self::getContainer()->get(Connection::class);
        $at = new \DateTimeImmutable(\sprintf('2025-06-%02d 10:00:00', $day));
        $connection->insert('allocation_stats_projection', [
            'id' => (int) $connection->fetchOne('SELECT COALESCE(MAX(id), 0) + 1 FROM allocation_stats_projection'),
            'import_id' => 1,
            'hospital_id' => $hospitalId,
            'state_id' => 1,
            'dispatch_area_id' => 1,
            'speciality_id' => $specialityId,
            'department_id' => 1,
            'assignment_id' => 1,
            'created_at' => $at->format('Y-m-d H:i:s'),
            'arrival_at' => $at->modify('+30 minutes')->format('Y-m-d H:i:s'),
            'created_year' => 2025,
            'created_quarter' => 2,
            'created_month' => 6,
            'created_week' => (int) $at->format('W'),
            'created_day' => $day,
            'created_weekday' => (int) $at->format('N'),
            'created_hour' => 10,
            'day_time_bucket_code' => 1,
            'shift_bucket_code' => 1,
            'transport_time_minutes' => 30,
            'urgency_code' => $urgency,
            'age' => $age,
        ]);
    }
}
