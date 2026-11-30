<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Functional\Controller;

use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\User\Domain\Factory\UserFactory;
use Doctrine\DBAL\Connection;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\HttpFoundation\Request;

/**
 * #578: the drawer names the hospitals whose data stop before the end of a finished period.
 * #1860: the volume figures that describe single hospitals (median, sufficient share, histogram) are for admins only.
 */
final class DataQualityDrawerFreshnessTest extends DashboardControllerTestCase
{
    use ClockSensitiveTrait;

    public function testTheDrawerListsHospitalsWithoutDataUpToThePeriodEnd(): void
    {
        self::mockTime('2026-11-29 12:00:00');
        $client = $this->createClientAsRoleUser();
        $complete = HospitalFactory::createOne(['name' => 'Klinikum Complete', 'isParticipating' => true]);
        $stopped = HospitalFactory::createOne(['name' => 'Klinikum Stopped', 'isParticipating' => true]);
        $this->cases((int) $complete->getId(), ['2026-10-02', '2026-10-31']);
        $this->cases((int) $stopped->getId(), ['2026-10-02', '2026-10-13']);

        $client->request(Request::METHOD_GET, '/statistics/data-quality/drawer?scope=public&period=month&year=2026&month=10');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains(
            '[data-testid="stats-data-quality-freshness-summary"]',
            '1 of 2 hospitals with data in the period has no data up to 31.10.2026.',
        );
        self::assertSelectorTextContains('[data-testid="stats-data-quality-freshness-list"]', 'Klinikum Stopped');
        self::assertSelectorTextContains('[data-testid="stats-data-quality-freshness-list"]', 'data up to 13.10.2026');
        self::assertSelectorTextNotContains('[data-testid="stats-data-quality-freshness-list"]', 'Klinikum Complete');
    }

    public function testOnlyAdministratorsSeeTheVolumeFiguresOfSingleHospitals(): void
    {
        self::mockTime('2026-11-29 12:00:00');
        $client = $this->createClientAsRoleUser();
        foreach (['Klinikum A', 'Klinikum B'] as $name) {
            $this->cases((int) HospitalFactory::createOne(['name' => $name, 'isParticipating' => true])->getId(), ['2026-10-02']);
        }
        $url = '/statistics/data-quality/drawer?scope=public&period=month&year=2026&month=10';

        $client->request(Request::METHOD_GET, $url);
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-testid="stats-data-quality-allocation-histogram"]');
        self::assertStringNotContainsString('Median per hospital', (string) $client->getResponse()->getContent());

        $client->loginUser(UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_ADMIN']]));
        $client->request(Request::METHOD_GET, $url);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="stats-data-quality-allocation-histogram"]');
        self::assertStringContainsString('Median per hospital', (string) $client->getResponse()->getContent());
    }

    /**
     * @param list<string> $days
     */
    private function cases(int $hospitalId, array $days): void
    {
        $connection = self::getContainer()->get(Connection::class);
        foreach ($days as $day) {
            $at = new \DateTimeImmutable($day.' 10:00:00');
            $connection->insert('allocation_stats_projection', [
                'id' => (int) $connection->fetchOne('SELECT COALESCE(MAX(id), 0) + 1 FROM allocation_stats_projection'),
                'import_id' => 1,
                'hospital_id' => $hospitalId,
                'state_id' => 1,
                'dispatch_area_id' => 1,
                'speciality_id' => 1,
                'department_id' => 1,
                'assignment_id' => 1,
                'created_at' => $at->format('Y-m-d H:i:s'),
                'arrival_at' => $at->format('Y-m-d H:i:s'),
                'created_year' => (int) $at->format('Y'),
                'created_quarter' => intdiv((int) $at->format('n') - 1, 3) + 1,
                'created_month' => (int) $at->format('n'),
                'created_week' => (int) $at->format('W'),
                'created_day' => (int) $at->format('j'),
                'created_weekday' => (int) $at->format('N'),
                'created_hour' => 10,
                'day_time_bucket_code' => 1,
                'shift_bucket_code' => 1,
                'transport_time_minutes' => 30,
                'urgency_code' => 1,
            ]);
        }
    }
}
