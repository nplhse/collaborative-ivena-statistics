<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Functional\Controller;

use App\Allocation\Domain\Enum\SubmissionRhythm;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Import\Domain\Enum\ImportStatus;
use App\Import\Domain\Enum\ImportType;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use Doctrine\DBAL\Connection;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\HttpFoundation\Request;

/**
 * #578: the drawer names the hospitals whose data stop before the end of a finished period.
 * ADR 051: in a period that reaches today, each hospital is checked against the period before last of its rhythm.
 * #1860: the volume figures that describe single hospitals (median, sufficient share, histogram) are for admins only.
 * #3004: the temporal data coverage limits the overall level; who sees the level and the days follows ADR 058.
 * #2802: the names of stale hospitals are for admins; other viewers see their own by name and the rest as a count.
 */
final class DataQualityDrawerFreshnessTest extends DashboardControllerTestCase
{
    use ClockSensitiveTrait;

    private const string DIMENSIONS = '[data-testid="stats-data-quality-dimensions-table"]';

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
     * #3004: the import covers January to June 2024, 182 of 366 days (49.7 %).
     */
    public function testAGapLowersTheOverallLevelAndTheOwnerSeesTheDays(): void
    {
        self::mockTime('2026-11-29 12:00:00');
        $client = self::createClient();
        $owner = UserFactory::createOne(['roles' => ['ROLE_USER']]);
        $this->deliver($owner, '2024-01-01', '2024-07-01');

        $client->loginUser($owner);
        $client->request(Request::METHOD_GET, '/statistics/data-quality/drawer?scope=public&period=year&year=2024');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-quality-indicator-badge-label="Low"]');
        self::assertSelectorTextContains('body', 'because data is missing for a part of the period');
        self::assertSelectorTextContains(self::DIMENSIONS, 'Data delivered for 182 of 366 days');
        self::assertSelectorTextContains(self::DIMENSIONS, '49.7%');
    }

    /**
     * #3004, ADR 058: 182 + 366 + 366 of 1,098 days (83.2 %) are Medium. The selection passes the comparison rule, so a
     * participant sees the level, but not the percentage and the days.
     */
    public function testOtherViewersSeeTheTemporalCoverageOnlyAsALevel(): void
    {
        self::mockTime('2026-11-29 12:00:00');
        $client = $this->createClientAsRoleUser();
        $this->deliver(UserFactory::createOne(), '2024-01-01', '2024-07-01');
        $this->deliver(UserFactory::createOne(), '2024-01-01', '2025-01-01');
        $this->deliver(UserFactory::createOne(), '2024-01-01', '2025-01-01');
        $url = '/statistics/data-quality/drawer?scope=public&period=year&year=2024';

        $client->request(Request::METHOD_GET, $url);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains(self::DIMENSIONS, 'Temporal data coverage Medium — Note: Data is missing for a part of the period');
        self::assertStringNotContainsString('83.2', (string) $client->getResponse()->getContent());
        self::assertStringNotContainsString('914', (string) $client->getResponse()->getContent());

        $client->loginUser(UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_ADMIN']]));
        $client->request(Request::METHOD_GET, $url);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains(self::DIMENSIONS, 'Data delivered for 914 of 1,098 days, added up over 3 hospitals');
    }

    /**
     * #3004, ADR 058: one foreign hospital fails the comparison rule. Its gap appears neither as a level nor in the
     * overall level: without it, three High dimensions and a Low volume are Medium, with it the level would be Low.
     */
    public function testAWithheldTemporalCoverageIsReplacedByANote(): void
    {
        self::mockTime('2026-11-29 12:00:00');
        $client = $this->createClientAsRoleUser();
        $this->deliver(UserFactory::createOne(), '2024-01-01', '2024-07-01');

        $client->request(Request::METHOD_GET, '/statistics/data-quality/drawer?scope=public&period=year&year=2024');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('[data-testid="stats-data-quality-temporal-coverage-note"]', 'This rating does not include the temporal data coverage.');
        self::assertSelectorTextNotContains(self::DIMENSIONS, 'Temporal data coverage');
        self::assertSelectorExists('[data-quality-indicator-badge-label="Medium"]');
    }

    /**
     * A hospital with one import for the given period and two cases on its first two days.
     */
    private function deliver(User $owner, string $from, string $toExclusive): void
    {
        $hospital = HospitalFactory::createOne(['isParticipating' => true, 'owner' => $owner]);
        $import = ImportFactory::createOne([
            'hospital' => $hospital,
            'createdBy' => $owner,
            'type' => ImportType::ALLOCATION,
            'status' => ImportStatus::COMPLETED,
            'exportStartsAt' => new \DateTimeImmutable($from),
            'exportEndsAt' => new \DateTimeImmutable($toExclusive),
        ]);
        $first = new \DateTimeImmutable($from);
        $this->cases((int) $hospital->getId(), [$first->format('Y-m-d'), $first->modify('+1 day')->format('Y-m-d')], (int) $import->getId());
    }

    /**
     * @param list<string> $days
     */
    private function cases(int $hospitalId, array $days, int $importId = 1): void
    {
        $connection = self::getContainer()->get(Connection::class);
        foreach ($days as $day) {
            $at = new \DateTimeImmutable($day.' 10:00:00');
            $connection->insert('allocation_stats_projection', [
                'id' => (int) $connection->fetchOne('SELECT COALESCE(MAX(id), 0) + 1 FROM allocation_stats_projection'),
                'import_id' => $importId,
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
