<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Functional\Controller;

use App\Allocation\Domain\Enum\SubmissionRhythm;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\User\Domain\Factory\UserFactory;
use Doctrine\DBAL\Connection;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\HttpFoundation\Request;

/**
 * #578: the drawer names the hospitals whose data stop before the end of a finished period.
 * ADR 051: in a period that reaches today, each hospital is checked against the period before last of its rhythm.
 * #1860: the volume figures that describe single hospitals (median, sufficient share, histogram) are for admins only.
 * #2802: the names of stale hospitals are for admins; other viewers see their own by name and the rest as a count.
 */
final class DataQualityDrawerFreshnessTest extends DashboardControllerTestCase
{
    use ClockSensitiveTrait;

    public function testTheDrawerListsHospitalsWithoutDataUpToThePeriodEnd(): void
    {
        self::mockTime('2026-11-29 12:00:00');
        $client = $this->createClientAsAdministrator();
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

    /**
     * #3004: the last day with data comes from 2025, so it says nothing about the missing months July to December 2024.
     */
    public function testTheSentenceDoesNotClaimCompleteDataForAHospitalWithMissingMonths(): void
    {
        self::mockTime('2026-11-29 12:00:00');
        $client = $this->createClientAsAdministrator();
        $hospital = HospitalFactory::createOne(['name' => 'Klinikum Gap', 'isParticipating' => true]);
        $this->cases((int) $hospital->getId(), ['2024-01-10', '2024-06-20', '2025-01-10']);

        $client->request(Request::METHOD_GET, '/statistics/data-quality/drawer?scope=public&period=year&year=2024');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains(
            '[data-testid="stats-data-quality-freshness-summary"]',
            'The data of the hospital reach at least up to 31.12.2024. Months before that may be missing.',
        );
    }

    public function testInAPeriodReachingTodayEachHospitalFollowsItsRhythm(): void
    {
        // On 6 December 2026: monthly needs data up to 31 October, quarterly up to 30 June 2026.
        self::mockTime('2026-12-06 09:00:00');
        $client = $this->createClientAsAdministrator();
        $quarterlyOk = HospitalFactory::createOne(['name' => 'Klinikum On Time', 'isParticipating' => true, 'submissionRhythm' => SubmissionRhythm::Quarterly]);
        $quarterlyLate = HospitalFactory::createOne(['name' => 'Klinikum Quarterly Late', 'isParticipating' => true, 'submissionRhythm' => SubmissionRhythm::Quarterly]);
        $notChosen = HospitalFactory::createOne(['name' => 'Klinikum Not Chosen', 'isParticipating' => true]);
        $this->cases((int) $quarterlyOk->getId(), ['2026-01-10', '2026-06-30']);
        $this->cases((int) $quarterlyLate->getId(), ['2026-01-10', '2026-06-29']);
        $this->cases((int) $notChosen->getId(), ['2026-01-10', '2026-06-30']);

        $client->request(Request::METHOD_GET, '/statistics/data-quality/drawer?scope=public&period=all');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains(
            '[data-testid="stats-data-quality-freshness-summary"]',
            '2 of 3 hospitals with data in the period have no data up to the end of the month, quarter or year before last of their import rhythm.',
        );
        $list = '[data-testid="stats-data-quality-freshness-list"]';
        self::assertSelectorTextContains($list, 'Klinikum Quarterly Late');
        self::assertSelectorTextContains($list, 'data up to 29.06.2026 · quarterly');
        self::assertSelectorTextContains($list, 'data up to 30.06.2026 · monthly');
        self::assertSelectorTextNotContains($list, 'Klinikum On Time');
        self::assertStringContainsString('monthly 31.10.2026, quarterly 30.06.2026, yearly 31.12.2024', (string) $client->getResponse()->getContent());
    }

    public function testOtherViewersSeeOnlyTheirOwnStaleHospitalsByName(): void
    {
        self::mockTime('2026-11-29 12:00:00');
        $client = self::createClient();
        $participant = UserFactory::createOne(['roles' => ['ROLE_USER']]);
        $own = HospitalFactory::createOne(['name' => 'Klinikum Own Late', 'isParticipating' => true, 'owner' => $participant]);
        $foreign = HospitalFactory::createOne(['name' => 'Klinikum Foreign Late', 'isParticipating' => true, 'owner' => UserFactory::createOne()]);
        $complete = HospitalFactory::createOne(['name' => 'Klinikum Complete', 'isParticipating' => true, 'owner' => UserFactory::createOne()]);
        $this->cases((int) $own->getId(), ['2026-10-02', '2026-10-13']);
        $this->cases((int) $foreign->getId(), ['2026-10-02', '2026-10-20']);
        $this->cases((int) $complete->getId(), ['2026-10-02', '2026-10-31']);
        $url = '/statistics/data-quality/drawer?scope=public&period=month&year=2026&month=10';
        $list = '[data-testid="stats-data-quality-freshness-list"]';

        $client->loginUser($participant);
        $client->request(Request::METHOD_GET, $url);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-testid="stats-data-quality-freshness-summary"]', '2 of 3 hospitals');
        self::assertSelectorTextContains($list, 'Klinikum Own Late');
        self::assertSelectorTextNotContains($list, 'Klinikum Foreign Late');
        self::assertSelectorTextNotContains($list, '20.10.2026');
        self::assertSelectorTextSame('[data-testid="stats-data-quality-freshness-others"]', '1 more hospital');

        $client->loginUser(UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_ADMIN']]));
        $client->request(Request::METHOD_GET, $url);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains($list, 'Klinikum Own Late');
        self::assertSelectorTextContains($list, 'Klinikum Foreign Late');
        self::assertSelectorNotExists('[data-testid="stats-data-quality-freshness-others"]');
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
     * #2795: one foreign hospital (owned by another user) with 2 cases fails the comparison rule, so total and mean are hidden from a
     * participant; administrators see 2 and 2.0.
     */
    public function testTotalAndMeanFollowTheComparisonRule(): void
    {
        self::mockTime('2026-11-29 12:00:00');
        $client = $this->createClientAsRoleUser();
        $this->cases((int) HospitalFactory::createOne(['name' => 'Klinikum Alone', 'isParticipating' => true, 'owner' => UserFactory::createOne()])->getId(), ['2026-10-02', '2026-10-03']);
        $url = '/statistics/data-quality/drawer?scope=public&period=month&year=2026&month=10';

        $client->request(Request::METHOD_GET, $url);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('[data-testid="stats-data-quality-allocation-total"]', '—');
        self::assertSelectorTextSame('[data-testid="stats-data-quality-allocation-mean"]', '—');

        $client->loginUser(UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_ADMIN']]));
        $client->request(Request::METHOD_GET, $url);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('[data-testid="stats-data-quality-allocation-total"]', '2');
        self::assertSelectorTextSame('[data-testid="stats-data-quality-allocation-mean"]', '2.0');
    }

    /**
     * #2795: three foreign hospitals with 2, 2 and 3 cases pass the comparison rule, so a participant sees 7 and 2.3.
     */
    public function testTotalAndMeanAreShownWhenTheResultPasses(): void
    {
        self::mockTime('2026-11-29 12:00:00');
        $client = $this->createClientAsRoleUser();
        foreach (['Klinikum A' => ['2026-10-02', '2026-10-03'], 'Klinikum B' => ['2026-10-02', '2026-10-03'], 'Klinikum C' => ['2026-10-02', '2026-10-03', '2026-10-04']] as $name => $days) {
            $this->cases((int) HospitalFactory::createOne(['name' => $name, 'isParticipating' => true, 'owner' => UserFactory::createOne()])->getId(), $days);
        }

        $client->request(Request::METHOD_GET, '/statistics/data-quality/drawer?scope=public&period=month&year=2026&month=10');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('[data-testid="stats-data-quality-allocation-total"]', '7');
        self::assertSelectorTextSame('[data-testid="stats-data-quality-allocation-mean"]', '2.3');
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
