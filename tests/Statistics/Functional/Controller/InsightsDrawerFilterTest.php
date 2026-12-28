<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Functional\Controller;

use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\SpecialityFactory;
use App\User\Domain\Factory\UserFactory;
use Doctrine\DBAL\Connection;
use Symfony\Component\HttpFoundation\Request;

/**
 * #1041: Insights lists and dashboards read the filter drawer; a page about one speciality does not offer the
 * speciality field (E4). The comparison rule (#1857) is checked on the filtered cases.
 *
 * June 2025, seven cases in three hospitals:
 * - hospital A: urgency 1 in Kardio twice, urgency 2 in Neuro once
 * - hospital B: urgency 2 in Kardio and in Neuro once each
 * - hospital C: urgency 2 in Neuro twice
 *
 * With urgency = 1 two cases remain, both Kardio in hospital A.
 */
final class InsightsDrawerFilterTest extends DashboardControllerTestCase
{
    private const string PERIOD = 'scope=public&period=month&year=2025&month=6';

    public function testTheSpecialityListCountsTheFilteredCasesAndDoesNotOfferItsOwnField(): void
    {
        $client = $this->createClientAsAdministrator();
        [$alpha, $beta] = $this->arrangeCases();

        // speciality=Neuro is not offered on this page, so it sets no filter: Kardio keeps its 2 cases.
        $crawler = $client->request(Request::METHOD_GET, \sprintf('/statistics/insights/specialities?%s&urgency=1&speciality=%d', self::PERIOD, $beta));

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-testid="statistics-filter-speciality"]');
        self::assertSelectorExists('[data-testid="statistics-filter-department"]');
        self::assertSelectorTextContains('[data-testid="statistics-filters-drawer-trigger"]', '1');
        $rows = $crawler->filter('[data-testid="stats-insights-directory"] tbody tr')->each(
            static fn ($row): string => (string) preg_replace('/\s+/', ' ', trim($row->text())),
        );
        self::assertStringStartsWith('1 Kardio 2 100.0%', $rows[0]);
        self::assertStringStartsWith('2 Neuro 0 0.0%', $rows[1]);
    }

    public function testTheSpecialityDashboardIgnoresTheSpecialityFieldAndFiltersTheBaseline(): void
    {
        $client = $this->createClientAsAdministrator();
        [$alpha, $beta] = $this->arrangeCases();

        $client->request(Request::METHOD_GET, \sprintf('/statistics/insights/specialities/%d?%s&urgency=1&speciality=%d', $alpha, self::PERIOD, $beta));

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="statistics-filters-active"]');
        // Kardio with urgency 1: 2 cases, 100 % of the 2 filtered cases.
        self::assertSelectorTextContains('[data-testid="stats-indication-case-count"]', '2');
        self::assertSelectorTextContains('[data-testid="stats-indication-kpi"]', '100');
    }

    public function testADashboardWithoutCasesShowsOneNoteInsteadOfTheCards(): void
    {
        $client = $this->createClientAsAdministrator();
        [$alpha] = $this->arrangeCases();

        $client->request(Request::METHOD_GET, \sprintf('/statistics/insights/specialities/%d?scope=public&period=month&year=2025&month=5', $alpha));

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-testid="stats-insights-empty"]', 'No cases for this selection');
        self::assertSelectorTextContains('[data-testid="stats-insights-empty"]', 'There are no allocations for “Kardio”');
        self::assertSelectorExists('[data-testid="stats-insights-empty"] a[href="/statistics/?scope=public&period=month&year=2025&month=5"]');
        self::assertSelectorNotExists('[data-testid="stats-indication-dashboard"]');

        $client->request(Request::METHOD_GET, \sprintf('/statistics/insights/specialities/%d?%s&urgency=3', $alpha, self::PERIOD));

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-testid="stats-insights-empty"]', 'Reset filters');
    }

    public function testTheListIsWithheldWhenTheFilterLeavesOneHospital(): void
    {
        $client = $this->createClientAsRoleUser();
        $this->arrangeCases();

        // When the rule withholds the list is checked in InsightValueDirectoryServiceTest; this checks the page state.
        $client->request(Request::METHOD_GET, '/statistics/insights/specialities?'.self::PERIOD.'&urgency=1');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="stats-comparison-withheld"]');
        self::assertSelectorExists('[data-testid="stats-insights-directory-withheld"]');
        self::assertSelectorTextNotContains('[data-testid="stats-insights-directory"]', 'Kardio');
    }

    public function testTheOverviewWithholdsListsThatFailTheRuleAfterTheFilter(): void
    {
        $client = $this->createClientAsRoleUser();
        $this->arrangeCases();

        // Urgency 1 leaves hospital A alone: the specialities list is withheld (the cases carry no indication, so the
        // indication lists have nothing to show either way).
        $client->request(Request::METHOD_GET, '/statistics/insights?'.self::PERIOD.'&urgency=1');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="stats-comparison-withheld"]');
        self::assertSelectorExists('[data-testid="stats-insights-teaser-withheld-specialities"]');
        self::assertSelectorTextNotContains('[data-testid="stats-insights-teasers"]', 'Kardio');
    }

    /** #3288: Kardio has 3 cases in 2 hospitals, Neuro 4 cases in 3 hospitals; which cells hide is InsightValueDirectoryServiceTest. */
    public function testTheListAndTheOverviewShowTextsInsteadOfSmallCells(): void
    {
        $client = $this->createClientAsRoleUser();
        $this->arrangeCases();

        $crawler = $client->request(Request::METHOD_GET, '/statistics/insights/specialities?'.self::PERIOD);
        self::assertResponseIsSuccessful();
        $rows = $crawler->filter('[data-testid="stats-insights-directory"] tbody tr')->each(
            static fn ($row): string => (string) preg_replace('/\s+/', ' ', trim($row->text())),
        );
        self::assertSame(['1 Neuro < 10 —', '2 Kardio < 3 hospitals —'], $rows);
        self::assertSelectorExists('[data-testid="stats-insights-directory"] [data-testid="stats-cell-suppression-note"]');

        $client->request(Request::METHOD_GET, '/statistics/insights?'.self::PERIOD);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-testid="stats-insights-teaser-specialities"] ul', 'Kardio < 3 hospitals');
        self::assertSelectorExists('[data-testid="stats-cell-suppression-note"]');
    }

    /**
     * @return array{int, int} Kardio and Neuro speciality ids
     */
    private function arrangeCases(): array
    {
        $alpha = (int) SpecialityFactory::createOne(['name' => 'Kardio'])->getId();
        $beta = (int) SpecialityFactory::createOne(['name' => 'Neuro'])->getId();
        // Own owners: the factory would otherwise pick the logged-in user, whose own hospitals never trigger the rule.
        $a = (int) HospitalFactory::createOne(['name' => 'Klinikum A', 'isParticipating' => true, 'owner' => UserFactory::createOne()])->getId();
        $b = (int) HospitalFactory::createOne(['name' => 'Klinikum B', 'isParticipating' => true, 'owner' => UserFactory::createOne()])->getId();
        $c = (int) HospitalFactory::createOne(['name' => 'Klinikum C', 'isParticipating' => true, 'owner' => UserFactory::createOne()])->getId();

        $this->case($a, 1, $alpha, 2);
        $this->case($a, 1, $alpha, 3);
        $this->case($a, 2, $beta, 4);
        $this->case($b, 2, $alpha, 5);
        $this->case($b, 2, $beta, 6);
        $this->case($c, 2, $beta, 9);
        $this->case($c, 2, $beta, 10);

        return [$alpha, $beta];
    }

    private function case(int $hospitalId, int $urgency, int $specialityId, int $day): void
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
            'age' => 50,
        ]);
    }
}
