<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Functional\Controller;

use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\User\Domain\Factory\UserFactory;
use Doctrine\DBAL\Connection;
use Symfony\Component\HttpFoundation\Request;

/**
 * #1041: the closed-department page reads the filter drawer; it does not offer "department was closed" (E4). The
 * comparison rule (#1857) is checked on the filtered cases.
 *
 * June 2025, seven cases in three hospitals:
 * - hospital A: closed with urgency 1 twice, regular with urgency 2 once
 * - hospital B: closed with urgency 2 once, regular with urgency 2 once
 * - hospital C: closed with urgency 2 once, regular with urgency 2 once
 *
 * Unfiltered: 4 of 7 closed (57.1 %). With urgency = 1: 2 of 2 closed, all in hospital A.
 */
final class ClosedDepartmentDrawerFilterTest extends DashboardControllerTestCase
{
    private const string PAGE = '/statistics/closed-department-assignments?scope=public&period=month&year=2025&month=6';

    public function testThePageCountsTheFilteredCasesAndDoesNotOfferTheClosedField(): void
    {
        $client = $this->createClientAsAdministrator();
        $this->arrangeCases();

        $client->request(Request::METHOD_GET, self::PAGE);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-testid="stats-closed-department-kpi-share"]', '57.1');

        // departmentWasClosed=0 is not offered on this page, so it sets no filter.
        $crawler = $client->request(Request::METHOD_GET, self::PAGE.'&urgency=1&departmentWasClosed=0');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="statistics-filters-drawer"]');
        self::assertSelectorNotExists('[data-testid="statistics-filter-department-was-closed"]');
        self::assertSelectorTextContains('[data-testid="statistics-filters-drawer-trigger"]', '1');
        self::assertSelectorExists('[data-testid="statistics-filters-active"]');
        self::assertSelectorTextContains('[data-testid="stats-closed-department-kpi-share"]', '100.0%');
        self::assertStringContainsString(
            'urgency=1',
            (string) $crawler->filter('[data-testid="stats-closed-department-rankings-frame"]')->attr('src'),
        );
    }

    public function testTheFramesAndTheMapApplyTheFilter(): void
    {
        $client = $this->createClientAsAdministrator();
        [$a] = $this->arrangeCases();
        $query = \sprintf('scope=hospital&hospital=%d&period=month&year=2025&month=6&urgency=2', $a);

        $crawler = $client->request(Request::METHOD_GET, '/statistics/closed-department-assignments/details?'.$query);
        self::assertResponseIsSuccessful();
        $mapUrl = (string) $crawler->filter('[data-testid="stats-isochrone-origin-map-frame"]')->attr('src');
        self::assertStringContainsString('urgency=2', $mapUrl);
        self::assertStringContainsString('departmentWasClosed=1', $mapUrl);

        // Hospital A has no closed case with urgency 2.
        $client->request(Request::METHOD_GET, '/statistics/closed-department-assignments?'.$query);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="stats-closed-department-empty"]');
    }

    public function testThePageIsWithheldWhenTheFilterLeavesOneHospital(): void
    {
        $client = $this->createClientAsRoleUser();
        $this->arrangeCases();

        $client->request(Request::METHOD_GET, self::PAGE);
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-testid="stats-comparison-withheld"]');

        $client->request(Request::METHOD_GET, self::PAGE.'&urgency=1');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="stats-comparison-withheld"]');
        // The placeholder keeps the cards but shows no figures.
        self::assertSelectorNotExists('[data-testid="stats-closed-department-kpi-share"]');

        // A frame called directly with the filter stays empty, too.
        $client->request(Request::METHOD_GET, '/statistics/closed-department-assignments/rankings?scope=public&period=month&year=2025&month=6&urgency=1');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="stats-closed-department-rankings-withheld"]');
        self::assertSelectorNotExists('[data-testid="stats-closed-department-departments"]');
    }

    /**
     * @return array{int, int, int} hospital ids A, B and C
     */
    private function arrangeCases(): array
    {
        // Own owners: the factory would otherwise pick the logged-in user, whose own hospitals never trigger the rule.
        $a = (int) HospitalFactory::createOne(['name' => 'Klinikum A', 'isParticipating' => true, 'owner' => UserFactory::createOne()])->getId();
        $b = (int) HospitalFactory::createOne(['name' => 'Klinikum B', 'isParticipating' => true, 'owner' => UserFactory::createOne()])->getId();
        $c = (int) HospitalFactory::createOne(['name' => 'Klinikum C', 'isParticipating' => true, 'owner' => UserFactory::createOne()])->getId();

        $this->case($a, true, 1, 2);
        $this->case($a, true, 1, 3);
        $this->case($a, false, 2, 4);
        $this->case($b, true, 2, 5);
        $this->case($b, false, 2, 6);
        $this->case($c, true, 2, 9);
        $this->case($c, false, 2, 10);

        return [$a, $b, $c];
    }

    private function case(int $hospitalId, bool $closed, int $urgency, int $day): void
    {
        $connection = self::getContainer()->get(Connection::class);
        $at = new \DateTimeImmutable(\sprintf('2025-06-%02d 10:00:00', $day));
        $connection->insert('allocation_stats_projection', [
            'id' => (int) $connection->fetchOne('SELECT COALESCE(MAX(id), 0) + 1 FROM allocation_stats_projection'),
            'import_id' => 1,
            'hospital_id' => $hospitalId,
            'state_id' => 1,
            'dispatch_area_id' => 1,
            'speciality_id' => 1,
            'department_id' => 1,
            'assignment_id' => 1,
            'department_was_closed' => $closed ? 'true' : 'false',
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
